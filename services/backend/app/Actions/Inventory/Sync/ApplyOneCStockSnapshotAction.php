<?php

declare(strict_types=1);

namespace App\Actions\Inventory\Sync;

use App\Models\Inventory\ProductWarehouseStock;
use App\Models\Inventory\Warehouse;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;

class ApplyOneCStockSnapshotAction
{
    /**
     * @param list<array<string,mixed>> $rows
     * @return array{warehouse_rows:int,total_stock:float}
     */
    public function execute(Product $product, array $rows, ?string $expectedExternalId = null, ?string $basePrice = null, bool $syncPrice = false, bool $dryRun = false, bool $retryDerived = false, bool $preserveMissing = false): array
    {
        if ($expectedExternalId !== null) {
            return $this->reconcileExplicit($product, $rows, $expectedExternalId, $basePrice, $syncPrice, $dryRun, $retryDerived);
        }
        return DB::transaction(function () use ($product, $rows, $preserveMissing): array {
            // Составная форма сначала блокирует строку ТП, затем складские остатки.
            // Синхронизация 1С использует тот же порядок, не удерживая складскую строку в ожидании ТП.
            $fresh = Product::query()->lockForUpdate()->findOrFail($product->id);
            $product->setRawAttributes($fresh->getRawOriginal(), true)->setRelations([]);
            $affectedWarehouseIds = ProductWarehouseStock::query()
                ->where('product_id', $product->id)->pluck('warehouse_id')
                ->map(fn ($id) => (int) $id)->all();
            $seenWarehouseIds = [];
            $warehouseRows = 0;
            $blockedRows = 0;
            $fence = app(\App\Services\Inventory\OneCOrderStockFence::class);

            foreach ($rows as $row) {
                $stockExternalId = trim((string) (
                    $row['stockId']
                    ?? $row['stock_id']
                    ?? $row['warehouseId']
                    ?? $row['warehouse_id']
                    ?? ''
                ));

                if ($stockExternalId === '') {
                    continue;
                }

                $quantity = $this->normalizeQuantity(
                    $row['count']
                    ?? $row['quantity']
                    ?? $row['stock']
                    ?? 0
                );

                // Automatic sync uses existing exact mappings without
                // changing names, activation or pickup settings.
                $attributes = [
                    'name' => (string) ($row['stockName'] ?? $row['stock_name'] ?? $row['warehouseName'] ?? $row['warehouse_name'] ?? $stockExternalId),
                    'is_active' => true,
                ];
                $warehouse = Warehouse::query()->updateOrCreate(['external_id' => $stockExternalId], $attributes);

                ProductWarehouseStock::query()->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouse->id)->lockForUpdate()->first();
                if ($fence->pending($warehouse->id, $product->id)) {
                    $seenWarehouseIds[] = (int) $warehouse->id;
                    $blockedRows++;
                    $warehouseRows++;
                    continue;
                }
                ProductWarehouseStock::withoutEvents(function () use ($product, $warehouse, $quantity): void {
                    ProductWarehouseStock::query()->updateOrCreate(
                        [
                            'product_id' => $product->id,
                            'warehouse_id' => $warehouse->id,
                        ],
                        [
                            'quantity' => $quantity,
                        ]
                    );
                });

                $seenWarehouseIds[] = (int) $warehouse->id;
                $warehouseRows++;
            }

            // Ответ endpoint /stocks — снимок остатков товара.
            // Если склад исчез из ответа, старый остаток по этому складу должен стать нулём.
            $staleQuery = ProductWarehouseStock::query()
                ->where('product_id', $product->id)
                ->whereHas('warehouse', fn ($query) => $query
                    ->whereNotNull('external_id')
                    ->where('external_id', '!=', ''));

            if ($seenWarehouseIds !== []) {
                $staleQuery->whereNotIn(
                    'warehouse_id',
                    array_values(array_unique($seenWarehouseIds))
                );
            }

            // Retain legacy complete-snapshot semantics for unfenced rows only.
            // The strict automatic paths below never infer a zero from omission.
            foreach ($preserveMissing ? [] : $staleQuery->orderBy('warehouse_id')->lockForUpdate()->get() as $stale) {
                if ($fence->pending($stale->warehouse_id, $product->id)) {
                    $blockedRows++;
                    continue;
                }
                ProductWarehouseStock::withoutEvents(fn () => $stale->update(['quantity' => 0]));
            }

            $totalStock = (float) ProductWarehouseStock::query()
                ->where('product_id', $product->id)
                ->sum('quantity');

            $product->stock = $totalStock;
            $product->saveQuietly();

            $productId = (int) $product->id;
            $warehouseIds = array_values(array_unique(array_merge($affectedWarehouseIds, $seenWarehouseIds)));
            DB::afterCommit(function () use ($productId, $warehouseIds): void {
                app(\App\Observers\ProductWarehouseStockObserver::class)
                    ->invalidateFor([$productId], $warehouseIds);
            });

            return [
                'warehouse_rows' => $warehouseRows,
                'blocked_stock_rows' => $blockedRows,
                'total_stock' => $totalStock,
            ];
        });
    }

    /** Exactly mapped rows only. A missing row is not a zero; reserve columns never change. */
    private function reconcileExplicit(Product $product, array $rows, string $externalId, ?string $basePrice, bool $syncPrice, bool $dryRun, bool $retryDerived): array
    {
        if ($rows === [] || count($rows) > 500 || ($basePrice !== null
            && (! preg_match('/^\d{1,8}\.\d{2}$/D',$basePrice) || (float)$basePrice <= 0))) {
            throw new \UnexpectedValueException('invalid_snapshot');
        }
        $seen = [];
        foreach ($rows as $row) {
            $id = $row['stockId'] ?? null;
            $count = $row['count'] ?? null;
            if (! is_string($id) || $id === '' || trim($id) !== $id || mb_strlen($id)>36
                || ! is_numeric($count) || ! is_finite((float)$count) || (float)$count<0
                || round((float)$count)>999999999 || isset($seen[mb_strtolower($id)])) {
                throw new \UnexpectedValueException('invalid_snapshot');
            }
            $seen[mb_strtolower($id)] = true;
        }

        return DB::transaction(function () use ($product, $rows, $externalId, $basePrice, $syncPrice, $dryRun, $retryDerived): array {
            $parentId = $product->parent_product_id;
            $parent = $parentId ? Product::query()->lockForUpdate()->find($parentId) : null;
            $fresh = Product::query()->lockForUpdate()->findOrFail($product->id);
            if ((string) $fresh->external_id !== $externalId || (int) $fresh->parent_product_id !== (int) $parentId
                || Product::where('external_id', $externalId)->whereKeyNot($fresh->id)->exists()) {
                throw new \RuntimeException('identity_changed');
            }
            if ($fresh->is_sellable_bundle || ($fresh->is_variable && ! $fresh->isVariant()) || $parent?->is_sellable_bundle) {
                return ['warehouse_rows'=>0,'changed_stock_rows'=>0,'missing_stock_rows'=>0,'blocked_stock_rows'=>0,'total_stock'=>(float)$fresh->stock,'price_result'=>'derived'];
            }

            $codes = array_column($rows, 'stockId');
            $warehouses = Warehouse::whereIn('external_id', $codes)->orderBy('id')->lockForUpdate()->get()->keyBy('external_id');
            foreach ($codes as $code) {
                $warehouse = $warehouses->get($code);
                if (! $warehouse || $warehouse->source_type !== 'physical' || $warehouse->stock_mode !== 'quantity') {
                    throw new \RuntimeException('unknown_warehouse');
                }
            }

            $existing = ProductWarehouseStock::query()->where('product_id', $fresh->id)
                ->orderBy('warehouse_id')->lockForUpdate()->get()->keyBy('warehouse_id');
            $totalStock = (float) $existing->sum('quantity');
            $missingWarehouseIds = $existing->keys()->diff($warehouses->pluck('id'))->all();
            $missingRows = $missingWarehouseIds === [] ? 0 : Warehouse::query()->whereIn('id', $missingWarehouseIds)
                ->whereNotNull('external_id')->where('external_id', '!=', '')
                ->where('source_type', 'physical')->where('stock_mode', 'quantity')->count();
            $changed = [];
            $blockedRows = 0;
            $fence = app(\App\Services\Inventory\OneCOrderStockFence::class);
            foreach ($rows as $row) {
                $warehouse = $warehouses->get($row['stockId']);
                $old = $existing->get($warehouse->id);
                $quantity = $this->normalizeQuantity($row['count']);
                if ($fence->pending($warehouse->id, $fresh->id)) {
                    $blockedRows++;
                    continue;
                }
                if ($old && (float) $old->quantity === $quantity) {
                    continue;
                }
                $totalStock += $quantity - (float) ($old?->quantity ?? 0);
                $changed[] = (int) $warehouse->id;
                if (! $dryRun) {
                    ProductWarehouseStock::withoutEvents(fn () => ProductWarehouseStock::query()->updateOrCreate(
                        ['product_id' => $fresh->id, 'warehouse_id' => $warehouse->id], ['quantity' => $quantity]
                    ));
                }
            }

            // Only ordinary base price from a valid 1C-linked physical item.
            // Explicit 1C price mode supersedes historical table price only;
            // explicit operator locks and every other field retain precedence.
            $priceResult = 'disabled';
            if ($syncPrice) {
                $priceResult = match (true) {
                    (bool) $fresh->onec_price_locked => 'locked',
                    $basePrice === null => 'unknown_price',
                    (float) $fresh->price === (float) $basePrice => 'unchanged',
                    default => 'changed',
                };
                if ($priceResult === 'changed') {
                    $fresh->price = $basePrice;
                }
            }
            $fresh->stock = $totalStock;
            $productChanged = $fresh->isDirty(['stock', 'price']);
            if (! $dryRun && $productChanged) {
                $fresh->saveQuietly();
                if ($priceResult === 'changed' && $parent) {
                    Product::syncParentPriceFromVariants($parent);
                }
            }
            if (! $dryRun && ($changed !== [] || $productChanged)) {
                $productId = (int) $fresh->id;
                DB::afterCommit(function () use ($productId, $changed, $priceResult, $fresh, $parent): void {
                    app(\App\Observers\ProductWarehouseStockObserver::class)->invalidateFor([$productId], $changed);
                    if ($priceResult === 'changed') {
                        $fresh->flushCache();
                        $parent?->flushCache();
                    }
                });
            }

            if (! $dryRun && ($priceResult === 'changed' || ($retryDerived && $priceResult === 'unchanged'))) {
                // A virtual kit locks its own root before its physical components.
                // Never enter that transaction while retaining the component/stock locks.
                DB::afterCommit(function () use ($fresh): void {
                    try {
                        app(\App\Services\Product\SellableBundle::class)->syncOffersUsingComponent((int) $fresh->id);
                    } catch (\Throwable $failure) {
                        throw new \RuntimeException('derived_pending', 0, $failure);
                    }
                });
            }

            return [
                'warehouse_rows' => count($rows),
                'changed_stock_rows' => count($changed),
                'blocked_stock_rows' => $blockedRows,
                'missing_stock_rows' => $missingRows,
                'total_stock' => $totalStock,
                'price_result' => $priceResult,
            ];
        });
    }

    private function normalizeQuantity(mixed $raw): float
    {
        $numeric = is_numeric($raw) ? (float) $raw : 0.0;

        return max(0.0, (float) round($numeric, 0, PHP_ROUND_HALF_UP));
    }
}
