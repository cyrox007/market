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

    public static function batchSize(): int
    {
        return min(20, max(2, (int) config(self::PREFIX.'stock_auto_batch_size', 20)));
    }

    public static function intervalMinutes(): int
    {
        return min(10080, max(60, (int) config(self::PREFIX.'stock_auto_interval_minutes', 720)));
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
            $started = hrtime(true);
            $limit = self::batchSize();
            // Reserve one retry slot so a failed SKU never blocks the scan
            // and cannot be starved by a large initial backlog.
            $retry = $this->due()->where('s.failure_count', '>', 0)
                ->orderBy('s.next_attempt_at')->orderBy('p.id')->first(['p.id','p.external_id']);
            $rows = $this->due()->when($retry, fn ($q) => $q->where('p.id','!=',$retry->id))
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

    /** Aggregate only: no payloads, identifiers, upstream credentials or error texts. */
    public function status(): array
    {
        $ready = Schema::hasTable(self::TABLE);
        $base = ['enabled'=>self::enabled(),'ready'=>$ready,'configuration_ready'=>self::configurationReady(),'batch_size'=>self::batchSize(),
            'due'=>0,'failed'=>0,'unknown_warehouse'=>0,'successful_positions'=>0,'last_attempt'=>null,'last_success'=>null];
        if (! $ready) {
            return $base;
        }
        $stats = $this->eligible()->whereColumn('s.external_id','=','p.external_id')->selectRaw(
            "MAX(s.last_attempt_at) AS last_attempt, MAX(s.last_success_at) AS last_success, SUM(CASE WHEN s.failure_count > 0 THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN s.last_result = 'unknown_warehouse' THEN 1 ELSE 0 END) AS unknown_warehouse, SUM(CASE WHEN s.last_success_at IS NOT NULL THEN 1 ELSE 0 END) AS successful_positions"
        )->first();
        return array_replace($base, [
            'due'=>$this->due()->count(),'failed'=>(int) $stats->failed,'unknown_warehouse'=>(int) $stats->unknown_warehouse,'successful_positions'=>(int) $stats->successful_positions,
            'last_attempt'=>$stats->last_attempt,'last_success'=>$stats->last_success,
        ]);
    }
}
