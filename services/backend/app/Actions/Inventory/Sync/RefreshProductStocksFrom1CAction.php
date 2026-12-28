<?php

declare(strict_types=1);

namespace App\Actions\Inventory\Sync;

use App\Models\Product\Product;
use App\Services\Inventory\Integrations\OneCInventoryStockClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class RefreshProductStocksFrom1CAction
{
    public function __construct(
        private readonly OneCInventoryStockClient $client,
        private readonly ApplyOneCStockSnapshotAction $applySnapshot
    ) {
    }

    /**
     * Обновить остатки товара. Для вариативного корневого товара обновляются
     * также его торговые предложения.
     *
     * @return array{
     *   targets:int,
     *   synced:int,
     *   skipped:int,
     *   errors:int,
     *   warehouse_rows:int,
     *   blocked_stock_rows:int,
     *   error_messages:list<string>
     * }
     */
    public function execute(Product $product): array
    {
        $targets = collect([$product]);

        if ($product->isVariable() && ! $product->isVariant()) {
            $targets = $targets->merge($product->variants()->get());
        }

        $result = $this->emptyResult();
        $result['targets'] = $targets->count();

        foreach ($targets as $target) {
            $externalId = trim((string) ($target->external_id ?? ''));

            if ($externalId === '') {
                $result['skipped']++;
                continue;
            }

            $this->refreshOne($target, $externalId, $result);
        }

        return $result;
    }

    /**
     * Обновить ровно одну локальную позицию по external_id.
     *
     * @return array{
     *   targets:int,
     *   synced:int,
     *   skipped:int,
     *   errors:int,
     *   warehouse_rows:int,
     *   blocked_stock_rows:int,
     *   error_messages:list<string>
     * }
     */
    public function executeByExternalId(string $externalId): array
    {
        $externalId = trim($externalId);

        if ($externalId === '') {
            $result = $this->emptyResult();
            $result['skipped'] = 1;

            return $result;
        }

        $product = Product::query()
            ->where('external_id', $externalId)
            ->first();

        if ($product === null) {
            $result = $this->emptyResult();
            $result['skipped'] = 1;

            Log::notice('1C stock refresh: local product not found', [
                'external_id' => $externalId,
            ]);

            return $result;
        }

        $result = $this->emptyResult();
        $result['targets'] = 1;

        $this->refreshOne($product, $externalId, $result);

        return $result;
    }

    /**
     * One known local position, strict snapshot, no legacy catalog import or
     * raw upstream failure logs. Return only a safe diagnostic category.
     */
    public function executeAutomatic(int $productId, string $externalId): string
    {
        $product = Product::find($productId);
        if (! $product || trim((string) $product->external_id) !== $externalId
            || Product::where('external_id', $product->external_id)->whereKeyNot($productId)->exists()) {
            return 'identity_changed';
        }
        $lock = Cache::lock('onec-stock-product:'.$productId, 900);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            $rows = $this->client->fetchProductStocks($externalId, strict: true);
            $result = $this->applySnapshot->execute($product, $rows, $externalId);
            return $result['blocked_stock_rows'] ? 'pending_order_movement' : ($result['missing_stock_rows'] ? 'partial_snapshot' : 'success');
        } catch (\UnexpectedValueException) {
            return 'invalid_snapshot';
        } catch (\Throwable $e) {
            return match ($e->getMessage()) {
                'identity_changed' => 'identity_changed',
                'api_configuration' => 'api_configuration',
                'unknown_warehouse' => 'unknown_warehouse',
                default => 'failed',
            };
        } finally {
            $lock->release();
        }
    }

    /** The caller owns the same per-SKU cache lock from before the bulk HTTP request. */
    public function applyAutomaticSnapshot(int $productId, string $externalId, array $entry, bool $syncPrice, bool $dryRun, bool $retryDerived = false): array
    {
        if (($entry['status'] ?? null) !== 'found') {
            return ['result' => $entry['status'] ?? 'invalid_snapshot'];
        }
        try {
            $product = Product::find($productId);
            if (! $product || (string) $product->external_id !== $externalId
                || Product::where('external_id', $externalId)->whereKeyNot($productId)->exists()) {
                return ['result' => 'identity_changed'];
            }
            $applied = $this->applySnapshot->execute($product, $entry['stocks'], $externalId, $entry['price'], $syncPrice, $dryRun, $retryDerived);
            return ['result' => $applied['blocked_stock_rows'] ? 'pending_order_movement' : ($applied['missing_stock_rows'] ? 'partial_snapshot' : 'success'), ...$applied];
        } catch (\Throwable $e) {
            if ($e->getMessage() === 'derived_pending') {
                return ['result' => 'derived_pending', 'price_result' => 'derived_pending'];
            }
            return ['result' => match ($e->getMessage()) {
                'identity_changed' => 'identity_changed',
                'unknown_warehouse' => 'unknown_warehouse',
                'invalid_snapshot' => 'invalid_snapshot',
                default => 'failed',
            }];
        }
    }

    public function fetchAutomaticStock(string $id): array
    {
        return $this->client->fetchProductStocks($id, strict:true);
    }

    public function fetchAutomaticPrice(string $id): ?string
    {
        return $this->client->fetchProductBasePrice($id);
    }

    public function fetchChangedProductIds(string $changedAfter): array
    {
        return $this->client->fetchChangedProductIds($changedAfter);
    }

    public function fetchAutomaticSnapshots(array $externalIds): array
    {
        return $this->client->fetchProductSnapshots($externalIds);
    }

    /**
     * @param array{
     *   targets:int,
     *   synced:int,
     *   skipped:int,
     *   errors:int,
     *   warehouse_rows:int,
     *   blocked_stock_rows:int,
     *   error_messages:list<string>
     * } $result
     */
    private function refreshOne(Product $product, string $externalId, array &$result): void
    {
        $lock = Cache::lock('onec-stock-product:'.$product->id, 900);
        $locked = false;
        try {
            $locked = $lock->get();
            if (! $locked) {
                throw new \RuntimeException('Обновление остатков этой позиции уже выполняется.');
            }
            $strict = RunAutomaticOneCStockRefresh::bulkEnabled() || RunAutomaticOneCStockRefresh::priceEnabled();
            $rows = $this->client->fetchProductStocks($externalId, strict:$strict);
            $applied = $this->applySnapshot->execute($product, $rows, $strict ? $externalId : null);

            $result['synced']++;
            $result['warehouse_rows'] += $applied['warehouse_rows'];
            $result['blocked_stock_rows'] += $applied['blocked_stock_rows'] ?? 0;
            if (($applied['blocked_stock_rows'] ?? 0) > 0) {
                $result['errors']++;
                $result['error_messages'][] = 'Часть остатков требует сверки движений заказов с 1С.';
            }

            Log::info('1C stock refresh: product updated', [
                'product_id' => $product->id,
                'external_id' => $externalId,
                'warehouse_rows' => $applied['warehouse_rows'],
                'blocked_stock_rows' => $applied['blocked_stock_rows'] ?? 0,
                'total_stock' => $applied['total_stock'],
            ]);
        } catch (\Throwable $e) {
            $result['errors']++;
            $result['error_messages'][] = $e->getMessage();

            Log::warning('1C stock refresh: product failed', [
                'product_id' => $product->id,
                'external_id' => $externalId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
    }

    /**
     * @return array{
     *   targets:int,
     *   synced:int,
     *   skipped:int,
     *   errors:int,
     *   warehouse_rows:int,
     *   blocked_stock_rows:int,
     *   error_messages:list<string>
     * }
     */
    private function emptyResult(): array
    {
        return [
            'targets' => 0,
            'synced' => 0,
            'skipped' => 0,
            'errors' => 0,
            'warehouse_rows' => 0,
            'blocked_stock_rows' => 0,
            'error_messages' => [],
        ];
    }
}
