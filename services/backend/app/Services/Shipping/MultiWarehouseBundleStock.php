<?php

namespace App\Services\Shipping;

use App\Models\Inventory\ProductWarehouseStock;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Product\Product;
use App\Models\Shipping\WarehouseDeliveryProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Atomic movement of real component SKUs across several warehouse sources.
 *
 * Called while the Order transaction is open. The single fulfillment_snapshot
 * contains an immutable allocation for each line and source. Sources are
 * locked in ascending warehouse+SKU order to reduce checkout deadlocks.
 */
class MultiWarehouseBundleStock
{
    private function allocations(array $quote): array
    {
        $allocations = $quote['warehouse_allocations'] ?? [];
        if (! is_array($allocations) || count($allocations) < 2) {
            throw ValidationException::withMessages(['delivery' => 'Не указан корректный состав складской отгрузки.']);
        }
        usort($allocations, fn ($a, $b) => ((int) $a['warehouse_id']) <=> ((int) $b['warehouse_id']));
        return $allocations;
    }

    private function verifySource(array $source, bool $outsideZone): Warehouse
    {
        $warehouse = Warehouse::lockForUpdate()->find($source['warehouse_id']);
        if ($warehouse?->physical_site_id) {
            $warehouse->setRelation('physicalSite', \App\Models\Inventory\PhysicalSite::lockForUpdate()
                ->find($warehouse->physical_site_id));
        }
        if (! $warehouse?->is_active || $warehouse->stock_mode !== $source['stock_mode']
            || hash('sha256', json_encode([$warehouse->getAttributes(),
                $warehouse->physicalSite?->getAttributes()])) !== ($source['warehouse_fingerprint'] ?? null)) {
            throw ValidationException::withMessages(['warehouse_id' => 'Один из складов изменился. Пересчитайте доставку.']);
        }
        if ($outsideZone && $source['profile_id'] === null) {
            return $warehouse;
        }
        $profile = WarehouseDeliveryProfile::lockForUpdate()->find($source['profile_id']);
        if (! $profile?->is_active || (int) $profile->warehouse_id !== (int) $warehouse->id
            || app(DeliveryProfileFingerprint::class)->make($profile, lock: true) !== ($source['profile_fingerprint'] ?? null)) {
            throw ValidationException::withMessages(['delivery' => 'Условия доставки с одного из складов изменились.']);
        }

        return $warehouse;
    }

    private function lines(array $allocations, bool $demand = false): array
    {
        $seen = [];
        $result = [];
        foreach ($allocations as $allocation) {
            foreach ($allocation['items'] ?? [] as $line) {
                $skuId = (int) ($line['product_id'] ?? 0);
                $qty = (int) ($line['quantity'] ?? 0);
                $preorder = (int) ($line['preorder_quantity'] ?? 0);
                if ($skuId < 1 || $qty < 1 || $preorder < 0 || $preorder > $qty || isset($seen[$allocation['warehouse_id'].':'.$skuId])) {
                    throw ValidationException::withMessages(['cart' => 'Некорректные складские позиции комплекта.']);
                }
                $seen[$allocation['warehouse_id'].':'.$skuId] = true;
                $result[] = [
                    'warehouse_id' => (int) $allocation['warehouse_id'],
                    'stock_mode' => $allocation['stock_mode'],
                    'product_id' => $skuId, 'quantity' => $demand ? $qty : $qty - $preorder,
                    'ordered_quantity' => $qty, 'preorder_quantity' => $preorder,
                ];
            }
        }
        return $result;
    }

    public function reserve(Order $order, array $quote): array
    {
        if (! config('bundles.multi_warehouse_enabled', false)) {
            throw ValidationException::withMessages(['delivery' => 'Отгрузка с нескольких складов пока недоступна.']);
        }
        $allocations = $this->allocations($quote);
        $sources = [];
        foreach ($allocations as $source) {
            $warehouse = $this->verifySource($source, ($quote['mode'] ?? null) === 'other_region');
            app(WarehouseCoverage::class)->assertOrderDeliveryAllowed($warehouse, $quote);
            $sources[$warehouse->id] = $warehouse;
        }
        $quote['demand_reservation'] = true;
        $lines = $this->lines($allocations, true);
        // Confirm the plan still accounts for every component, no extras.
        $planned = collect($lines)->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('ordered_quantity'))->sortKeys()->all();
        $requested = collect($quote['items'])->pluck('quantity', 'product_id')->sortKeys()->all();
        if ($planned !== $requested) {
            throw ValidationException::withMessages(['cart' => 'Состав складской отгрузки не совпадает с заказом.']);
        }

        // Validate and lock every SKU before changing any physical or reserved stock.
        $stocks = [];
        $backordered = [];
        $lockedProducts = Product::whereIn('id', array_column($lines, 'product_id'))
            ->lockForUpdate()->get()->keyBy('id');
        foreach ($lines as $line) {
            $sku = $lockedProducts->get($line['product_id']);
            if (! $sku || $sku->getRawOriginal('state') !== Product::ACTIVE) {
                throw ValidationException::withMessages(['cart' => 'Компонент больше недоступен.']);
            }
            if ($line['preorder_quantity'] > 0 && ! $sku->backorder) {
                throw ValidationException::withMessages(['cart' => 'Предзаказ компонента отключён.']);
            }
            $id = $line['warehouse_id'];
            if ($line['stock_mode'] === 'availability') {
                $availability = $sources[$id]->productAvailabilities()
                    ->where('product_id', $line['product_id'])->lockForUpdate()->first();
                if (! $availability?->available_to_order) {
                    if (! $sku->backorder || ! collect($quote['backorder_items'] ?? [])->contains(fn ($pending) => (int) $pending['product_id'] === (int) $sku->id && (int) ($pending['warehouse_id'] ?? 0) === (int) $id)) {
                        throw ValidationException::withMessages(['cart' => 'Один из компонентов больше недоступен под заказ.']);
                    }
                    $backordered[] = ['product_id' => $sku->id, 'warehouse_id' => $id, 'quantity' => $line['quantity']];
                }
                continue;
            }
            $stock = ProductWarehouseStock::where('warehouse_id', $id)
                ->where('product_id', $line['product_id'])->lockForUpdate()->first();
            $free = $stock ? app(\App\Services\Inventory\CartStockReservations::class)
                ->available($id, $line['product_id'], (float) $stock->quantity) : 0;
            if ($free < $line['quantity'] - $line['preorder_quantity']) {
                throw ValidationException::withMessages(['cart' => 'Остатки составляющих изменились. Пересчитайте доставку.']);
            }
            if ($free < $line['quantity']) {
                if (! $sku->backorder || ! collect($quote['backorder_items'] ?? [])->contains(fn ($pending) => (int) $pending['product_id'] === (int) $sku->id && (int) ($pending['warehouse_id'] ?? 0) === (int) $id)) {
                    throw ValidationException::withMessages(['cart' => 'Остатки составляющих на складах изменились. Обновите заказ.']);
                }
                $backordered[] = ['product_id' => $sku->id, 'warehouse_id' => $id, 'quantity' => $line['quantity']];
            }
            if (! $stock) {
                // A zero-quantity row records demand, NOT fabricated physical inventory.
                DB::table('product_warehouse_stocks')->insertOrIgnore([
                    'warehouse_id' => $id, 'product_id' => $sku->id,
                    'quantity' => 0, 'reserved_quantity' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $stock = ProductWarehouseStock::where('warehouse_id', $id)
                    ->where('product_id', $sku->id)->lockForUpdate()->firstOrFail();
            }
            $stocks[$id.':'.$line['product_id']] = $stock;
        }

        $reserveForLater = (bool) $order->cooling_until || $backordered !== []
            || ! empty($quote['contains_backorder']);
        if ($reserveForLater) {
            $quote['reservation_version'] = 2;
        }
        $quote['backorder_items'] = $backordered;
        $quote['contains_backorder'] = $backordered !== [];
        foreach ($lines as $line) {
            if ($line['stock_mode'] !== 'quantity') {
                continue;
            }
            $stock = $stocks[$line['warehouse_id'].':'.$line['product_id']];
            if ($reserveForLater) {
                $stock->increment('reserved_quantity', $line['quantity']);
                $quote['reservation_version'] = 2;
            } else {
                $stock->decrement('quantity', $line['quantity']);
                $product = Product::lockForUpdate()->findOrFail($line['product_id']);
                if ($product->stock !== null) {
                    $quote['global_stock_deltas'][$line['warehouse_id'].':'.$line['product_id']] =
                        min(max(0, (float) $product->stock), $line['quantity']);
                    $product->update(['stock' => max(0, (float) $product->stock - $line['quantity'])]);
                }
            }
            app(\App\Services\Inventory\CartStockReservations::class)->release($line['product_id']);
        }
        if ($order->cooling_until) { $quote['reservation_version'] = 2; }
        $quote['stock_state'] = 'reserved';
        return $quote;
    }

    /** Called while the order row is locked in the caller's DB transaction. */
    public function release(array $quote): array
    {
        foreach ($this->lines($this->allocations($quote), ! empty($quote['demand_reservation'])) as $line) {
            if ($line['stock_mode'] !== 'quantity') {
                continue;
            }
            $stock = ProductWarehouseStock::where('warehouse_id', $line['warehouse_id'])
                ->where('product_id', $line['product_id'])->lockForUpdate()->firstOrFail();
            if (($quote['reservation_version'] ?? 1) === 2) {
                if ($stock->reserved_quantity < $line['quantity']) {
                    throw ValidationException::withMessages(['stock' => 'Не удалось освободить резерв компонента.']);
                }
                $stock->decrement('reserved_quantity', $line['quantity']);
            } else {
                $stock->increment('quantity', $line['quantity']);
                $product = Product::lockForUpdate()->findOrFail($line['product_id']);
                if ($product->stock !== null) {
                    $product->increment('stock', $quote['global_stock_deltas'][$line['warehouse_id'].':'.$line['product_id']]
                        ?? $quote['global_stock_deltas'][$line['product_id']] ?? 0);
                }
            }
        }
        $quote['stock_state'] = 'released';
        return $quote;
    }

    private function verifyAvailabilityForConsumption(array $line): ?\App\Models\Inventory\SourceProductAvailability
    {
        return \App\Models\Inventory\SourceProductAvailability::where('warehouse_id', $line['warehouse_id'])
            ->where('product_id', $line['product_id'])->lockForUpdate()->first();
    }

    public function consume(array $quote): array
    {
        $lines = $this->lines($this->allocations($quote), ! empty($quote['demand_reservation']));
        $stocks = [];
        foreach ($lines as $line) {
            if ($line['stock_mode'] === 'availability') {
                $availability = $line['quantity'] > 0
                    ? $this->verifyAvailabilityForConsumption($line) : null;
                if (! $availability?->available_to_order) {
                    throw ValidationException::withMessages(['stock' => 'Компонент под заказ ещё не поступил от поставщика.']);
                }
                continue;
            }
            $stock = ProductWarehouseStock::where('warehouse_id', $line['warehouse_id'])
                ->where('product_id', $line['product_id'])->lockForUpdate()->firstOrFail();
            if ($stock->quantity < $line['quantity'] || $stock->reserved_quantity < $line['quantity']) {
                throw ValidationException::withMessages(['stock' => 'Недостаточный остаток/резерв одного из компонентов.']);
            }
            $stocks[] = [$stock, $line['quantity']];
        }
        foreach ($stocks as [$stock, $qty]) {
            $stock->decrement('quantity', $qty);
            $stock->decrement('reserved_quantity', $qty);
        }
        $quote['stock_state'] = 'consumed';
        return $quote;
    }
}
