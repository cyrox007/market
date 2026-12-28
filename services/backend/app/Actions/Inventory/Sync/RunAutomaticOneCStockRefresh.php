<?php

declare(strict_types=1);

namespace App\Actions\Inventory\Sync;

use App\Models\Product\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Fair, bounded reconciliation of existing local SKU only, independent of all queues. */
final class RunAutomaticOneCStockRefresh
{
    private const TABLE = 'onec_stock_refresh_states';
    private const PREFIX = 'catalog_import.config.svetofor_1c.';

    public static function enabled(): bool
    {
        return (bool) config(self::PREFIX.'stock_auto_enabled', false);
    }

    public static function configurationReady(): bool
    {
        return parse_url((string) config(self::PREFIX.'base_url'), PHP_URL_SCHEME) === 'https'
            && (Cache::getDefaultDriver() !== 'array' || app()->environment('testing'));
    }

    public static function bulkEnabled(): bool
    {
        return (bool) config(self::PREFIX.'stock_bulk_enabled', false);
    }

    public static function priceEnabled(): bool
    {
        return (bool) config(self::PREFIX.'price_auto_enabled', false);
    }

    public static function managesPrice(Product $product, ?bool $manualLock = null): bool
    {
        // The explicit price flag is source authority, independently of the
        // scheduler (including operator-only initial reconciliation).
        $code = (string) $product->external_id;
        return self::priceEnabled() && $product->exists && $code !== '' && trim($code) === $code && mb_strlen($code) <= 36
            && ! $product->is_sellable_bundle && ! ($product->is_variable && ! $product->isVariant())
            && ! $product->parentProduct?->is_sellable_bundle
            && ! ($manualLock ?? (bool) $product->onec_price_locked);
    }

    /** Other import paths must not overwrite an existing managed or explicitly locked base price. */
    public static function preservesBasePriceFromImport(Product $product): bool
    {
        return $product->exists && ((bool) $product->onec_price_locked || self::managesPrice($product));
    }

    private static function bulkBatchSize(): int
    {
        return min(200, max(2, (int) config(self::PREFIX.'stock_bulk_batch_size', 200)));
    }

    private static function bulkBatches(): int
    {
        return min(20, max(1, (int) config(self::PREFIX.'stock_bulk_batches_per_minute', 15)));
    }

    public static function batchSize(): int
    {
        return self::bulkEnabled() ? self::bulkBatchSize() * self::bulkBatches()
            : min(20, max(2, (int) config(self::PREFIX.'stock_auto_batch_size', 20)));
    }

    public static function intervalMinutes(): int
    {
        return self::bulkEnabled() ? min(10080, max(5, (int) config(self::PREFIX.'stock_bulk_interval_minutes', 5)))
            : min(10080, max(60, (int) config(self::PREFIX.'stock_auto_interval_minutes', 720)));
    }

    public function __construct(private RefreshProductStocksFrom1CAction $refresh) {}

    private function eligible()
    {
        return DB::table('products as p')->whereNotNull('p.external_id')->whereRaw("TRIM(p.external_id) <> ''")
            ->leftJoin(self::TABLE.' as s', 's.product_id', '=', 'p.id');
    }

    private function due()
    {
        return $this->eligible()->where(function ($query): void {
            $query->whereNull('s.product_id')->orWhereColumn('s.external_id', '<>', 'p.external_id')
                ->orWhere('s.next_attempt_at', '<=', now());
            if (self::bulkEnabled()) {
                $query->orWhere(fn ($healthy) => $healthy->where('s.failure_count', 0)->where(function ($due): void {
                    $due->where('s.last_success_at', '<=', now()->subMinutes(self::intervalMinutes()));
                    if (self::priceEnabled()) {
                        $due->orWhereNull('s.last_price_result');
                    }
                }));
            }
        });
    }

    public function execute(): array
    {
        $stats = ['attempted'=>0,'success'=>0,'failed'=>0];
        if (! self::enabled() || ! self::configurationReady() || ! Schema::hasTable(self::TABLE)) {
            return $stats;
        }
        $lock = Cache::lock('onec-stock-auto-batch', 900);
        if (! $lock->get()) {
            return $stats;
        }
        try {
            if (self::bulkEnabled() || self::priceEnabled()) {
                return $this->runBulk(false);
            }
            $started = hrtime(true);
            $limit = self::batchSize();
            // Reserve one retry slot so a failed SKU never blocks the scan
            // and cannot be starved by a large initial backlog.
            $retry = $this->due()->where('s.failure_count', '>', 0)
                ->orderBy('s.next_attempt_at')->orderBy('p.id')->first(['p.id','p.external_id']);
            $rows = $this->due()->when($retry, fn ($q) => $q->where('p.id','!=',$retry->id))
                ->when(Schema::hasColumn(self::TABLE,'priority_requested_at'), fn ($q) => $q->orderByDesc('s.priority_requested_at'))
                ->orderBy('s.last_attempt_at')->orderBy('p.id')
                ->limit($limit - (int) ($retry !== null))->get(['p.id','p.external_id']);
            if ($retry) {
                $rows->prepend($retry);
            }
            foreach ($rows as $row) {
                // At most 35 seconds before starting another request, plus a
                // capped 12-second in-flight HTTP request; no full-list burst.
                if (hrtime(true)-$started >= 35_000_000_000) {
                    break;
                }
                $id = (int) $row->id;
                $external = trim((string) $row->external_id);
                if (! Product::whereKey($id)->where('external_id',$row->external_id)->exists()) {
                    continue;
                }
                $state = DB::table(self::TABLE)->where('product_id',$id)->first();
                $same = $state && $state->external_id === $row->external_id;
                $failures = $same ? (int) $state->failure_count : 0;
                // Record before contacting upstream: crashes become due again
                // after a bounded retry delay, never a successful refresh.
                try {
                    DB::table(self::TABLE)->updateOrInsert(['product_id'=>$id], [
                        'external_id'=>$row->external_id,'last_attempt_at'=>now(),
                        'last_success_at'=>$same ? $state->last_success_at : null,
                        'next_attempt_at'=>now()->addMinutes(5),'failure_count'=>min(20,$failures+1),'last_result'=>'incomplete',
                    ]);
                } catch (\Illuminate\Database\QueryException $error) {
                    if (! Product::find($id)) {
                        continue;
                    }
                    throw $error;
                }
                $result = $this->refresh->executeAutomatic($id,$external);
                $stats['attempted']++;
                $success = $result === 'success';
                $stats[$success ? 'success' : 'failed']++;
                $failures = $success ? 0 : min(20,$failures+1);
                $delay = $success ? self::intervalMinutes() : min(60,5 * (2 ** min(4,$failures-1)));
                DB::table(self::TABLE)->where('product_id',$id)->update([
                    'last_success_at'=>$success ? now() : ($same ? $state->last_success_at : null),
                    'next_attempt_at'=>now()->addMinutes($delay),'failure_count'=>$failures,'last_result'=>$result,
                    ...($success && Schema::hasColumn(self::TABLE,'priority_requested_at') ? ['priority_requested_at'=>null] : []),
                ]);
            }
            if ($stats['attempted']) {
                Log::info('1C automatic stock batch completed', $stats);
            }
            return $stats;
        } finally {
            $lock->release();
        }
    }

    public function requestReconciliation(): void
    {
        if (! self::enabled() || (! self::bulkEnabled() && ! self::priceEnabled()) || ! Schema::hasTable(self::TABLE)) {
            return;
        }
        DB::table(self::TABLE)->where('failure_count', 0)->update(['next_attempt_at'=>now()]);
    }

    /** Dry run: compare read-only API snapshots in ID pages; no SKU or state mutations. */
    public function preview(int $afterId = 0, ?int $maxBatches = null, bool $priorityOnly = false): array
    {
        if (! self::configurationReady()) {
            throw new \RuntimeException('api_configuration');
        }
        $lock = Cache::lock('onec-stock-auto-batch', 900);
        if (! $lock->get()) {
            throw new \RuntimeException('busy');
        }
        try {
            return $this->runBulk(true, $afterId, true, $maxBatches, $priorityOnly);
        } finally {
            $lock->release();
        }
    }

    /** Explicit bounded one-time scan without enabling the scheduler. */
    public function initialPass(int $afterId = 0, ?int $maxBatches = null, bool $priorityOnly = false): array
    {
        if (! self::configurationReady() || self::enabled()) {
            throw new \RuntimeException('api_configuration');
        }
        $lock = Cache::lock('onec-stock-auto-batch', 900);
        if (! $lock->get()) {
            throw new \RuntimeException('busy');
        }
        try {
            return $this->runBulk(false, $afterId, true, $maxBatches, $priorityOnly);
        } finally {
            $lock->release();
        }
    }

    /** Register only existing exact IDs from one bounded recent change list. */
    public function prioritizeChanged(string $changedAfter, bool $dryRun): array
    {
        if (! self::configurationReady() || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?Z$/D',$changedAfter)) {
            throw new \RuntimeException('api_configuration');
        }
        $since = \Carbon\CarbonImmutable::parse($changedAfter);
        if ($since->isFuture() || $since->lt(now()->subHours(72))) {
            throw new \RuntimeException('api_configuration');
        }
        $lock = Cache::lock('onec-stock-auto-batch',900);
        if (! $lock->get()) {
            throw new \RuntimeException('busy');
        }
        try {
            $ids = $this->refresh->fetchChangedProductIds($changedAfter);
            $matched = 0;
            foreach (array_chunk($ids,200) as $chunk) {
                $matched += DB::transaction(function () use ($chunk,$dryRun): int {
                    $rows = Product::whereIn('external_id',$chunk)->orderBy('id')->lockForUpdate()->get(['id','external_id'])
                        ->filter(fn ($row) => in_array($row->external_id,$chunk,true));
                    if (! $dryRun) {
                        $existing = DB::table(self::TABLE)->whereIn('product_id',$rows->pluck('id'))->get()->keyBy('product_id');
                        $at = now();
                        $writes = $rows->map(function ($row) use ($existing,$at): array {
                            $old = $existing->get($row->id);
                            $same = $old && $old->external_id === $row->external_id;
                            return [
                                'product_id'=>$row->id,'external_id'=>$row->external_id,
                                'last_attempt_at'=>$same ? $old->last_attempt_at : '1970-01-01 00:00:00',
                                'last_success_at'=>$same ? $old->last_success_at : null,
                                'next_attempt_at'=>$same && $old->failure_count>0 ? $old->next_attempt_at : $at,
                                'failure_count'=>$same ? $old->failure_count : 0,
                                'last_result'=>$same ? $old->last_result : 'priority_pending',
                                'last_price_result'=>$same ? $old->last_price_result : null,
                                'last_price_success_at'=>$same ? $old->last_price_success_at : null,
                                'priority_requested_at'=>$at,
                            ];
                        })->all();
                        if ($writes !== []) {
                            DB::table(self::TABLE)->upsert($writes,['product_id'],[
                                'external_id','last_attempt_at','last_success_at','next_attempt_at','failure_count','last_result',
                                'last_price_result','last_price_success_at','priority_requested_at']);
                        }
                    }
                    return $rows->count();
                });
            }
            return ['upstream_ids'=>count($ids),'existing_positions'=>$matched,'dry_run'=>$dryRun];
        } finally {
            $lock->release();
        }
    }

    private function runBulk(bool $dryRun, int $afterId = 0, bool $scanById = false, ?int $maxBatches = null, bool $priorityOnly = false): array
    {
        $started = hrtime(true);
        $stats = ['attempted'=>0, 'success'=>0, 'failed'=>0, 'requests'=>0, 'stock_rows_changed'=>0, 'missing_stock_rows'=>0,
            'price_changed'=>0, 'price_unchanged'=>0, 'price_locked'=>0, 'price_authority_conflict'=>0,
            'price_unknown_price'=>0, 'price_derived'=>0, 'price_disabled'=>0, 'last_product_id'=>$afterId,
            'complete'=>false, 'deferred_priority_positions'=>0, 'failures'=>[]];
        $bulk = self::bulkEnabled();
        $pageSize = $bulk ? self::bulkBatchSize() : 1;
        $limit = min($bulk ? self::bulkBatches() : self::batchSize(), max(1,$maxBatches ?? 20));
        for ($batch = 0; $batch < $limit && hrtime(true) - $started < 35_000_000_000; $batch++) {
            $query = $scanById ? $this->eligible()->where('p.id', '>', $stats['last_product_id'])->orderBy('p.id')
                : $this->due()->orderByDesc('s.priority_requested_at')->orderBy('s.last_attempt_at')->orderBy('p.id');
            if ($priorityOnly) {
                $query->whereNotNull('s.priority_requested_at');
                if (! $dryRun) {
                    $query->where('s.next_attempt_at','<=',now());
                }
            }
            $rows = $query->limit($pageSize)->get(['p.id','p.external_id','s.external_id as state_external_id',
                's.failure_count','s.last_success_at','s.last_result as previous_result','s.last_price_result','s.last_price_success_at','s.priority_requested_at']);
            if ($rows->isEmpty()) {
                $stats['complete'] = true;
                if ($scanById && $priorityOnly && ! $dryRun) {
                    $stats['deferred_priority_positions'] = $this->eligible()->where('p.id','>',$stats['last_product_id'])
                        ->whereNotNull('s.priority_requested_at')->count();
                    $stats['complete'] = $stats['deferred_priority_positions'] === 0;
                }
                break;
            }
            $locks = [];
            $ids = [];
            $outcomes = [];
            $at = now();
            try {
                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $external = (string) $row->external_id;
                    if ($external === '' || trim($external) !== $external || mb_strlen($external) > 36) {
                        $outcomes[$id] = ['result'=>'identity_changed'];
                        continue;
                    }
                    $lock = Cache::lock('onec-stock-product:'.$id,900);
                    if (! $lock->get()) {
                        $outcomes[$id] = ['result'=>'busy'];
                        continue;
                    }
                    $locks[$id] = $lock;
                    $ids[] = $external;
                }
                if (! $dryRun) {
                    $this->persistBulkStates($rows, [], $at, true);
                }
                $payload = [];
                $previousCursor = $stats['last_product_id'];
                if ($ids !== []) {
                    try {
                        $stats['requests']++;
                        if ($bulk) {
                            $payload = $this->refresh->fetchAutomaticSnapshots(array_values(array_unique($ids)));
                        } else {
                            $id = $ids[0];
                            $stocks = $this->refresh->fetchAutomaticStock($id);
                            $price = null;
                            if (self::priceEnabled()) {
                                $stats['requests']++;
                                $price = $this->refresh->fetchAutomaticPrice($id);
                            }
                            $payload = [$id=>['status'=>'found','stocks'=>$stocks,'price'=>$price]];
                        }
                    } catch (\Throwable $e) {
                        foreach ($rows as $row) {
                            if (isset($locks[$row->id])) {
                                $outcomes[$row->id] = ['result' => $e instanceof \UnexpectedValueException ? 'invalid_snapshot' : 'api_failure'];
                            }
                        }
                    }
                }
                foreach ($rows as $row) {
                    $id = (int) $row->id;
                    $outcome = $outcomes[$id] ?? $this->refresh->applyAutomaticSnapshot(
                        $id, (string) $row->external_id, $payload[$row->external_id] ?? ['status'=>'invalid_snapshot'],
                        self::priceEnabled(), $dryRun, ($row->last_price_result === 'derived_pending' || in_array($row->previous_result, ['incomplete','derived_pending'], true))
                    );
                    $outcomes[$id] = $outcome;
                    $stats['attempted']++;
                    $success = $outcome['result'] === 'success';
                    $stats[$success ? 'success' : 'failed']++;
                    if (isset($outcome['changed_stock_rows'])) {
                        $stats['stock_rows_changed'] += $outcome['changed_stock_rows'];
                        $stats['missing_stock_rows'] += $outcome['missing_stock_rows'];
                        $key = 'price_'.$outcome['price_result'];
                        $stats[$key] = ($stats[$key] ?? 0) + 1;
                    }
                    if (! $success) {
                        $result = $outcome['result'];
                        $stats['failures'][$result] = ($stats['failures'][$result] ?? 0) + 1;
                    }
                    if ($scanById) {
                        $stats['last_product_id'] = $id;
                    }
                }
                if (! $dryRun) {
                    $this->persistBulkStates($rows, $outcomes, $at, false);
                }
                // Whole upstream failure (including rate limiting): wait for next scheduler invocation.
                if ($ids !== [] && $payload === []) {
                    if ($scanById) { $stats['last_product_id'] = $previousCursor; }
                    break;
                }
            } finally {
                foreach ($locks as $lock) {
                    $lock->release();
                }
            }
        }
        if ($scanById && ! $this->eligible()->where('p.id', '>', $stats['last_product_id'])->when($priorityOnly,fn ($q)=>$q->whereNotNull('s.priority_requested_at'))->exists()) {
            $stats['complete'] = true;
        }
        if (! $dryRun && $stats['attempted']) {
            Log::info('1C bulk reconciliation completed', $stats);
        }
        return $stats;
    }

    private function persistBulkStates($rows, array $outcomes, $at, bool $incomplete): void
    {
        // Product deletion / code change during HTTP must not resurrect stale state.
        DB::transaction(function () use ($rows, $outcomes, $at, $incomplete): void {
            $current = Product::query()->whereIn('id', $rows->pluck('id'))->orderBy('id')->lockForUpdate()->pluck('external_id', 'id');
            $writes = [];
            foreach ($rows as $row) {
                $id = (int) $row->id;
                if ($current->get($id) !== $row->external_id) {
                    continue;
                }
                $same = $row->state_external_id === $row->external_id;
                $outcome = $outcomes[$id] ?? ['result'=>'incomplete'];
                $success = $outcome['result'] === 'success';
                $failures = $success ? 0 : min(20, ($same ? (int) $row->failure_count : 0) + 1);
                $delay = $success ? self::intervalMinutes() : ($incomplete ? 5 : min(60, 5 * (2 ** min(4, $failures-1))));
                $price = $outcome['price_result'] ?? ($same ? ($row->previous_result === 'incomplete' ? 'derived_pending' : $row->last_price_result) : null);
                $writes[] = [
                    'product_id'=>$id, 'external_id'=>$row->external_id,
                    'last_attempt_at'=>$at, 'last_success_at'=>$success ? now() : ($same ? $row->last_success_at : null),
                    'next_attempt_at'=>now()->addMinutes($delay), 'failure_count'=>$failures, 'last_result'=>$outcome['result'],
                    'last_price_result'=>$price,
                    'priority_requested_at'=>$success ? null : ($same ? $row->priority_requested_at : null),
                    'last_price_success_at'=>isset($outcome['price_result']) && in_array($price, ['changed','unchanged'],true) ? now() : ($same ? $row->last_price_success_at : null),
                ];
            }
            if ($writes !== []) {
                DB::table(self::TABLE)->upsert($writes, ['product_id'], ['external_id','last_attempt_at','last_success_at','next_attempt_at',
                    'failure_count','last_result','last_price_result','last_price_success_at','priority_requested_at']);
            }
        });
    }

    /** Aggregate only: no payloads, identifiers, upstream credentials or error texts. */
    public function status(): array
    {
        $ready = Schema::hasTable(self::TABLE);
        $base = ['enabled'=>self::enabled(),'ready'=>$ready,'configuration_ready'=>self::configurationReady(),'batch_size'=>self::batchSize(),'bulk_enabled'=>self::bulkEnabled(),'price_enabled'=>self::priceEnabled(),
            'price_conflicts'=>0,'price_locked'=>0,'price_unknown'=>0,'partial_positions'=>0,
            'due'=>0,'failed'=>0,'unknown_warehouse'=>0,'successful_positions'=>0,'last_attempt'=>null,'last_success'=>null];
        if (! $ready) {
            return $base;
        }
        $stats = $this->eligible()->whereColumn('s.external_id','=','p.external_id')->selectRaw(
            "MAX(s.last_attempt_at) AS last_attempt, MAX(s.last_success_at) AS last_success, SUM(CASE WHEN s.failure_count > 0 THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN s.last_result = 'unknown_warehouse' THEN 1 ELSE 0 END) AS unknown_warehouse, SUM(CASE WHEN s.last_result = 'partial_snapshot' THEN 1 ELSE 0 END) AS partial_positions, SUM(CASE WHEN s.last_success_at IS NOT NULL THEN 1 ELSE 0 END) AS successful_positions"
        )->first();
        $price = Schema::hasColumn(self::TABLE, 'last_price_result') ? $this->eligible()->whereColumn('s.external_id','=','p.external_id')
            ->selectRaw("SUM(CASE WHEN s.last_price_result = 'authority_conflict' THEN 1 ELSE 0 END) AS conflicts, SUM(CASE WHEN s.last_price_result = 'locked' THEN 1 ELSE 0 END) AS locked, SUM(CASE WHEN s.last_price_result = 'unknown_price' THEN 1 ELSE 0 END) AS unknown")->first() : null;
        return array_replace($base, [
            'price_conflicts'=>(int) ($price?->conflicts ?? 0), 'price_locked'=>(int) ($price?->locked ?? 0), 'price_unknown'=>(int) ($price?->unknown ?? 0),
            'due'=>$this->due()->count(),'failed'=>(int) $stats->failed,'partial_positions'=>(int)$stats->partial_positions,'unknown_warehouse'=>(int) $stats->unknown_warehouse,'successful_positions'=>(int) $stats->successful_positions,
            'last_attempt'=>$stats->last_attempt,'last_success'=>$stats->last_success,
        ]);
    }
}
