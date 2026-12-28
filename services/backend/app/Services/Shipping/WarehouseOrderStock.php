<?php

namespace App\Services\Shipping;

use App\Models\Inventory\ProductWarehouseStock;
use App\Models\Order\Order;
use App\Models\Product\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarehouseOrderStock
{
    private function physicalItems(array $quote): \Illuminate\Support\Collection
    {
        return collect($quote['items'])->map(function (array $item) use ($quote): array {
            if (empty($quote['demand_reservation'])) { $item['quantity'] -= (int) ($item['preorder_quantity'] ?? 0); }
            return $item;
        })->filter(fn ($item) => $item['quantity'] > 0)->sortBy('product_id');
    }

    /** Called inside the order transaction, before payment is initialized. */
    public function reserve(Order $order): void
    {
        $quote = $order->fulfillment_snapshot;
        if (! $quote || isset($quote['stock_state'])) {
            return;
        }
        if (($quote['stock_mode'] ?? null) === 'multi') {
            $quote = app(MultiWarehouseBundleStock::class)->reserve($order, $quote);
            app(\App\Services\Inventory\OneCOrderStockFence::class)->record($order->id, $quote);
            $order->update(['fulfillment_snapshot' => $quote]);
            return;
        }
        if (($quote['mode'] ?? null) === 'pickup') {
            $quote['backorder_items'] = collect($quote['items'])->filter(fn ($item) => ($item['preorder_quantity'] ?? 0) > 0)->values()->all();
        }
        $ids = [$quote['warehouse_id'], $quote['pickup_destination']['warehouse_id'] ?? $quote['warehouse_id']];
        $lockedWarehouses = \App\Models\Inventory\Warehouse::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $warehouse = $lockedWarehouses->get($quote['warehouse_id']);
        if ($warehouse?->physical_site_id) {
            $warehouse->setRelation('physicalSite', \App\Models\Inventory\PhysicalSite::lockForUpdate()->find($warehouse->physical_site_id));
        }
        if (! $warehouse?->is_active || $warehouse->stock_mode !== $quote['stock_mode']) {
            throw ValidationException::withMessages(['delivery' => 'Условия доставки изменились. Пересчитайте заказ.']);
        }
        if (($quote['mode'] ?? null) === 'pickup') {
            $destination = $warehouse;
            if (! empty($quote['pickup_destination'])) {
                $destination = $lockedWarehouses->get($quote['pickup_destination']['warehouse_id']);
                if ($destination?->physical_site_id) {
                    $destination->setRelation('physicalSite', \App\Models\Inventory\PhysicalSite::lockForUpdate()->find($destination->physical_site_id));
                }
                if (! $destination || $destination->id === $warehouse->id || $warehouse->source_type !== 'physical'
                    || WarehousePickup::fingerprint($destination) !== $quote['pickup_destination']['warehouse_fingerprint']) {
                    throw ValidationException::withMessages(['pickup_ready' => 'Условия самовывоза изменились.']);
                }
            }
            $store = ! empty($quote['store_id']) ? \App\Models\Page\Store::lockForUpdate()->find($quote['store_id']) : null;
            $missingStore = ! empty($quote['store_id']) && ! $store;
            $changedStore = $store && isset($quote['store_fingerprint'])
                && hash('sha256', json_encode($store->getAttributes())) !== $quote['store_fingerprint'];
            if ($missingStore || ! app(PickupReadiness::class)->ready($destination, $store)) {
                throw ValidationException::withMessages(['warehouse_id' => 'Самовывоз в выбранной точке больше недоступен.']);
            }
            // Re-evaluate the absolute readiness date on the locked current
            // schedule. A clock boundary can change it without a model edit.
            if (isset($quote['pickup_signature'])) {
                $calendar = app(PickupReadyDate::class);
                $crossSource = $destination->id !== $warehouse->id;
                $preorder = (bool) ($quote['has_preorders'] ?? false) || $crossSource;
                $ready = $calendar->forPoint($destination, $store, $preorder);
                if ($crossSource) { $ready['label'] = 'Срок уточняется'; }
                if (! hash_equals($quote['pickup_signature'], $calendar->signature($destination, $store, $ready, $preorder, $crossSource ? $warehouse : null))) {
                    throw ValidationException::withMessages(['pickup_ready' => 'Условия самовывоза изменились.']);
                }
            }
            if ($changedStore) {
                throw ValidationException::withMessages(['warehouse_id' => 'Самовывоз в выбранной точке больше недоступен.']);
            }
        } else {
            $profile = \App\Models\Shipping\WarehouseDeliveryProfile::lockForUpdate()->find($quote['profile_id']);
            if (! $profile?->is_active || $profile->warehouse_id !== $warehouse->id
                || hash('sha256', json_encode($profile->getAttributes())) !== ($quote['profile_fingerprint'] ?? null)) {
                throw ValidationException::withMessages(['delivery' => 'Условия доставки изменились. Пересчитайте заказ.']);
            }
        }
        if (isset($quote['warehouse_fingerprint']) && hash('sha256', json_encode([$warehouse->getAttributes(), $warehouse->physicalSite?->getAttributes()])) !== $quote['warehouse_fingerprint']) {
            throw ValidationException::withMessages(['delivery' => 'Параметры склада изменились. Пересчитайте заказ.']);
        }
        if ($quote['stock_mode'] === 'availability') {
            if (isset($quote['_handling_weight_units'])) {
                $products = Product::whereIn('id', array_column($quote['items'], 'product_id'))
                    ->orderBy('id')->lockForUpdate()->get();
                app(WarehouseServices::class)->assertShipmentWeight($quote, $products);
            }
            $quotedBackorders = $quote['backorder_items'] ?? [];
            $quote['backorder_items'] = [];
            $quote['contains_backorder'] = false;
            foreach ($quote['items'] as $item) {
                $availability = $warehouse->productAvailabilities()->where('product_id', $item['product_id'])->lockForUpdate()->first();
                if (! $availability?->available_to_order) {
                    $sku = Product::lockForUpdate()->findOrFail($item['product_id']);
                    if (! $sku->backorder || ! collect($quotedBackorders)->contains(fn ($pending) => (int) $pending['product_id'] === (int) $sku->id)) {
                        throw ValidationException::withMessages(['cart' => 'Товар больше недоступен под заказ.']);
                    }
                    $quote['backorder_items'][] = ['product_id' => (int) $sku->id,
                        'quantity' => (int) $item['quantity'], 'warehouse_id' => (int) $warehouse->id];
                    $quote['contains_backorder'] = true;
                    $quote['reservation_version'] = 2;
                }
            }
        }
        if ($quote['stock_mode'] === 'quantity') {
            $quote['demand_reservation'] = true;
            $stocks = [];
            $products = Product::whereIn('id', array_column($quote['items'], 'product_id'))
                ->lockForUpdate()->get()->keyBy('id');
            app(WarehouseServices::class)->assertShipmentWeight($quote, $products);
            $backordered = [];
            foreach (collect($quote['items'])->sortBy('product_id') as $item) {
                $sku = $products->get($item['product_id']);
                if (! $sku || $sku->getRawOriginal('state') !== Product::ACTIVE) {
                    throw ValidationException::withMessages(['cart' => 'Компонент больше недоступен.']);
                }
                $stock = ProductWarehouseStock::where('warehouse_id', $quote['warehouse_id'])
                    ->where('product_id', $item['product_id'])->lockForUpdate()->first();
                $free = $stock ? app(\App\Services\Inventory\CartStockReservations::class)
                    ->available($stock->warehouse_id, $stock->product_id, (float) $stock->quantity) : 0;
                if (($item['preorder_quantity'] ?? 0) > 0 && ! $sku->backorder) {
                    throw ValidationException::withMessages(['cart' => 'Предзаказ товара отключён. Пересчитайте заказ.']);
                }
                if (! empty($quote['requires_source_confirmation']) && $free < (int) $item['quantity']) {
                    throw ValidationException::withMessages(['pickup_ready' => 'Остатки склада-источника изменились.']);
                }
                if ($free < (int) $item['quantity'] - (int) ($item['preorder_quantity'] ?? 0)) {
                    throw ValidationException::withMessages(['cart' => 'Остатки выбранного склада изменились. Пересчитайте доставку.']);
                }
                if ($free < $item['quantity']) {
                    if (! $sku->backorder || ! collect($quote['backorder_items'] ?? [])->contains(fn ($pending) => (int) $pending['product_id'] === (int) $sku->id)) {
                        throw ValidationException::withMessages(['cart' => 'Остатки выбранного склада изменились. Пересчитайте доставку.']);
                    }
                    $backordered[] = ['product_id' => (int) $sku->id,
                        'quantity' => (int) $item['quantity'], 'warehouse_id' => (int) $warehouse->id];
                }
                if (! $stock) {
                    DB::table('product_warehouse_stocks')->insertOrIgnore([
                        'warehouse_id' => $warehouse->id, 'product_id' => $sku->id,
                        'quantity' => 0, 'reserved_quantity' => 0,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $stock = ProductWarehouseStock::where('warehouse_id', $warehouse->id)
                        ->where('product_id', $sku->id)->lockForUpdate()->firstOrFail();
                }
                $stocks[$item['product_id']] = $stock;
            }
            $reserveForLater = (bool) $order->cooling_until || $backordered !== []
                || ! empty($quote['contains_backorder']);
            $quote['backorder_items'] = $backordered;
            $quote['contains_backorder'] = $backordered !== [];
            foreach (collect($quote['items'])->sortBy('product_id') as $item) {
                $stock = $stocks[$item['product_id']];
                if ($reserveForLater) {
                    $stock->increment('reserved_quantity', $item['quantity']);
                    $quote['reservation_version'] = 2;
                } else {
                    $stock->decrement('quantity', $item['quantity']);
                }
                app(\App\Services\Inventory\CartStockReservations::class)->release((int) $item['product_id']);
                $product = Product::lockForUpdate()->findOrFail($item['product_id']);
                if (! $reserveForLater && $product->stock !== null) {
                    $quote['global_stock_deltas'][$item['product_id']] = min(max(0, (float) $product->stock), $item['quantity']);
                    $product->update(['stock' => max(0, (float) $product->stock - $item['quantity'])]);
                }
            }
        }
        $quote['stock_state'] = 'reserved';
        app(\App\Services\Inventory\OneCOrderStockFence::class)->record($order->id, $quote);
        $order->update(['fulfillment_snapshot' => $quote]);
    }

    public function release(Order $order): array
    {
        return DB::transaction(function () use ($order): array {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $quote = $locked->fulfillment_snapshot;
            if (($quote['stock_state'] ?? null) !== 'reserved') {
                return [];
            }
            if (($quote['stock_mode'] ?? null) === 'multi') {
                $quote = app(MultiWarehouseBundleStock::class)->release($quote);
                app(\App\Services\Inventory\OneCOrderStockFence::class)->record($locked->id, $quote);
                $locked->update(['fulfillment_snapshot' => $quote]);
                return collect($quote['warehouse_allocations'])->map(fn (array $source): array => [
                    'success' => true, 'warehouse_id' => $source['warehouse_id'],
                ])->all();
            }
            if ($quote['stock_mode'] === 'quantity') {
                foreach ($this->physicalItems($quote) as $item) {
                    $stock = ProductWarehouseStock::where('warehouse_id', $quote['warehouse_id'])
                        ->where('product_id', $item['product_id'])->lockForUpdate()->firstOrFail();
                    if (($quote['reservation_version'] ?? 1) === 2) {
                        if ($stock->reserved_quantity < $item['quantity']) {
                            throw ValidationException::withMessages(['stock' => 'Резерв для отмены изменился.']);
                        }
                        $stock->decrement('reserved_quantity', $item['quantity']);
                    } else {
                        $stock->increment('quantity', $item['quantity']);
                    }
                    $product = Product::lockForUpdate()->findOrFail($item['product_id']);
                    if (($quote['reservation_version'] ?? 1) === 1 && $product->stock !== null) {
                        $product->increment('stock', $quote['global_stock_deltas'][$item['product_id']] ?? 0);
                    }
                }
            }
            $quote['stock_state'] = 'released';
            app(\App\Services\Inventory\OneCOrderStockFence::class)->record($locked->id, $quote);
            $locked->update(['fulfillment_snapshot' => $quote]);

            return [['success' => true, 'warehouse_id' => $quote['warehouse_id']]];
        });
    }

    public function consume(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $quote = $locked->fulfillment_snapshot;
            if (($quote['stock_state'] ?? null) !== 'reserved' || ($quote['reservation_version'] ?? 1) !== 2) { return; }
            if (($quote['stock_mode'] ?? null) === 'multi') {
                $quote = app(MultiWarehouseBundleStock::class)->consume($quote);
                app(\App\Services\Inventory\OneCOrderStockFence::class)->record($locked->id, $quote);
                $locked->update(['fulfillment_snapshot' => $quote]);
                return;
            }
            if (($quote['stock_mode'] ?? null) === 'availability') {
                foreach ($quote['items'] as $item) {
                    $availability = \App\Models\Inventory\SourceProductAvailability::where('warehouse_id', $quote['warehouse_id'])
                        ->where('product_id', $item['product_id'])->lockForUpdate()->first();
                    if (! $availability?->available_to_order) {
                        throw ValidationException::withMessages(['stock' => 'Компонент под заказ ещё не доступен у поставщика.']);
                    }
                }
                $quote['stock_state'] = 'consumed';
                app(\App\Services\Inventory\OneCOrderStockFence::class)->record($locked->id, $quote);
                $locked->update(['fulfillment_snapshot' => $quote]);
                return;
            }
            foreach ($this->physicalItems($quote) as $item) {
                $stock = ProductWarehouseStock::where('warehouse_id', $quote['warehouse_id'])->where('product_id', $item['product_id'])->lockForUpdate()->firstOrFail();
                if ($stock->quantity < $item['quantity'] || $stock->reserved_quantity < $item['quantity']) {
                    throw ValidationException::withMessages(['stock' => 'Остаток/резерв изменился. Требуется сверка склада.']);
                }
                $stock->decrement('quantity', $item['quantity']);
                $stock->decrement('reserved_quantity', $item['quantity']);
            }
            $quote['stock_state'] = 'consumed';
            app(\App\Services\Inventory\OneCOrderStockFence::class)->record($locked->id, $quote);
            $locked->update(['fulfillment_snapshot' => $quote]);
        });
    }
}
