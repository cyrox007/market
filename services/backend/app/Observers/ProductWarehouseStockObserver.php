<?php

namespace App\Observers;

use App\Events\ProductWarehouseStockChanged;
use App\Models\Inventory\ProductWarehouseStock;
use App\Models\Product\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ProductWarehouseStockObserver
{
    public function updating(ProductWarehouseStock $stock): void
    {
        $stock->rememberCacheInvalidationOriginal();
    }

    public function deleting(ProductWarehouseStock $stock): void
    {
        $stock->rememberCacheInvalidationOriginal();
    }

    public function created(ProductWarehouseStock $stock): void
    {
        $this->invalidateFor([(int) $stock->product_id], [(int) $stock->warehouse_id]);
        $this->dispatchChanged($stock, 'created');
    }

    public function updated(ProductWarehouseStock $stock): void
    {
        $before = $stock->cacheInvalidationOriginal();
        $productIds = [(int) $stock->product_id, (int) ($before['product_id'] ?? 0)];
        $warehouseIds = [(int) $stock->warehouse_id, (int) ($before['warehouse_id'] ?? 0)];
        if ($stock->wasChanged(['quantity', 'reserved_quantity', 'warehouse_id', 'product_id'])) {
            $this->invalidateFor($productIds, $warehouseIds);
        }
        if ($stock->wasChanged(['quantity', 'warehouse_id', 'product_id'])) {
            $this->dispatchChanged($stock, 'updated');
        }
    }

    public function deleted(ProductWarehouseStock $stock): void
    {
        $before = $stock->cacheInvalidationOriginal();
        $this->invalidateFor(
            [(int) $stock->product_id, (int) ($before['product_id'] ?? 0)],
            [(int) $stock->warehouse_id, (int) ($before['warehouse_id'] ?? 0)],
        );
        $this->dispatchChanged($stock, 'deleted');
    }

    /** Invalidate only affected SKU cards and warehouse-scoped availability pages. */
    public function invalidateFor(array $productIds, array $warehouseIds): void
    {
        $affectedProductIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $products = Product::query()->whereKey($affectedProductIds)
            ->get(['id', 'parent_product_id', 'slug'])->keyBy('id');
        $cacheProductIds = $affectedProductIds;
        foreach ($products as $product) {
            if ($product->parent_product_id) {
                $cacheProductIds[] = (int) $product->parent_product_id;
            }
        }
        $cacheProductIds = array_values(array_unique($cacheProductIds));
        $cacheProducts = Product::query()->whereKey($cacheProductIds)
            ->get(['id', 'slug'])->keyBy('id');

        foreach ($cacheProductIds as $productId) {
            Cache::forever('fulfillment_product_revision:'.$productId, (string) Str::uuid());
            $product = $cacheProducts->get($productId);

            Cache::forget(Product::cacheKey('show_'.$productId));
            if ($product && filled($product->slug)) {
                Cache::forget(Product::cacheKey('show_'.$product->slug));
            }
            if (in_array(config('cache.default'), ['redis', 'memcached'], true)) {
                try {
                    Cache::tags(['product_show_'.$productId])->flush();
                } catch (\Throwable) {
                    // Plain keys and revisions also protect stores without cache tags.
                }
            }
        }

        foreach (array_values(array_unique(array_filter(array_map('intval', $warehouseIds)))) as $warehouseId) {
            Cache::forever('fulfillment_warehouse_revision:'.$warehouseId, (string) Str::uuid());
        }

        // Requests without a selected destination use this separate global availability scope.
        Cache::forever('fulfillment_revision:all', (string) Str::uuid());
    }

    private function dispatchChanged(ProductWarehouseStock $stock, string $action): void
    {
        $stock->loadMissing(['product', 'warehouse']);
        $productExternalId = (string) ($stock->product?->external_id ?? '');
        $warehouseExternalId = (string) ($stock->warehouse?->external_id ?? '');
        if ($productExternalId === '' || $warehouseExternalId === '') {
            return;
        }

        event(new ProductWarehouseStockChanged(
            stockId: (int) $stock->id,
            productExternalId: $productExternalId,
            warehouseExternalId: $warehouseExternalId,
            quantity: $action === 'deleted' ? 0.0 : (float) $stock->quantity,
            action: $action,
        ));
    }
}
