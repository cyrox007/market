<?php

namespace App\Services\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Page\Store;
use App\Services\Address\AddressDirectoryClient;
use App\Services\Address\BuildingCoordinates;

class WarehousePickup
{
    public static function fingerprint(Warehouse $warehouse): string
    {
        return hash('sha256', json_encode([$warehouse->getAttributes(), $warehouse->physicalSite?->getAttributes()]));
    }

    /** Точка покупателя по объекту справочника: дом или центр населённого пункта. */
    public function customerPoint(string $directoryExternalId): ?array
    {
        $snapshot = app(AddressDirectoryClient::class)->hierarchy($directoryExternalId);

        return app(BuildingCoordinates::class)->locate($snapshot);
    }

    public function select(int $warehouseId, ?int $storeId, array $lines, ?array $point): array
    {
        $lines = app(FulfillmentLines::class)->resolve($lines);
        $option = collect($this->options($lines, $point))->first(fn ($row) => $row['warehouse_id'] === $warehouseId && $row['store_id'] === $storeId);
        if (! $option) {
            throw \Illuminate\Validation\ValidationException::withMessages(['warehouse_id' => 'Точка самовывоза недоступна или недостаточно остатков.']);
        }

        // Public warehouse_id identifies the requested pickup point. Reservation
        // continues to use the original single source warehouse contract.
        if (! empty($option['pickup_destination'])) {
            $option['warehouse_id'] = $option['source_warehouse_id'];
            $option['warehouse_external_id'] = $option['source_warehouse_external_id'];
            $option['warehouse_fingerprint'] = $option['source_warehouse_fingerprint'];
        }
        return [...$option, 'mode' => 'pickup', 'stock_mode' => 'quantity', 'profile_id' => null,
            'delivery_cost' => 0.0, 'assembly_cost' => 0.0, 'base_price' => 0.0,
            'delivery_days_min' => $option['ready']['days_min'], 'delivery_days_max' => $option['ready']['days_max'],
            'items' => collect($option['items'])->map(fn ($item) => [
                'product_id' => $item['product_id'], 'quantity' => $item['requested_quantity'],
                'preorder_quantity' => max(0, (int) $item['requested_quantity'] - (int) floor($item['source_available_quantity'] ?? $item['available_quantity'])),
            ])->values()->all()];
    }

    /** Catalog may offer "под заказ" for real remote stock only when the
     * selected locality has an actual pickup point. This does not claim local
     * availability or change delivery tariffs. */
    public function hasNearbyPoint(array $point): bool
    {
        $key = 'pickup_nearby_'.hash('sha256', json_encode($point));
        if (request()->attributes->has($key)) { return (bool) request()->attributes->get($key); }
        $warehouses = Warehouse::where('is_active', true)->where('source_type', 'physical')->where('stock_mode', 'quantity')
            ->where(fn ($q) => $q->where('pickup_enabled', true)->orWhereHas('stores', fn ($s) => $s->where('is_active', true)->where('pickup_enabled', true)))
            ->with(['physicalSite','stores' => fn ($q) => $q->where('is_active', true)->where('pickup_enabled', true)])->get();
        $ready = $warehouses->contains(function ($warehouse) use ($point) {
            $distance = app(WarehouseDistance::class)->kilometres($warehouse, $point['latitude'], $point['longitude']);
            return $distance !== null && $distance <= config('shipping.pickup.radius_km')
                && (app(PickupReadiness::class)->ready($warehouse)
                    || $warehouse->stores->contains(fn ($store) => app(PickupReadiness::class)->ready($warehouse, $store)));
        });
        request()->attributes->set($key, $ready);
        return $ready;
    }

    /** Ближайшие пункты выдачи, если хотя бы один из них в пределах радиуса самовывоза. */
    public function options(array $lines, ?array $point): array
    {
        $lines = app(FulfillmentLines::class)->resolve($lines);
        if (! $lines || ! $point) {
            return [];
        }
        $quantities = collect($lines)->groupBy('product_id')->map(fn ($rows) => $rows->sum('quantity'));
        $backorders = \App\Models\Product\Product::whereIn('id', $quantities->keys())->pluck('backorder', 'id');
        $warehouses = Warehouse::where('is_active', true)->where('source_type', 'physical')->where('stock_mode', 'quantity')
            ->orderBy('id')->with(['physicalSite', 'stores' => fn ($s) => $s->where('is_active', true)->where('pickup_enabled', true),
                'productStocks' => fn ($s) => $s->whereIn('product_id', $quantities->keys())])->get();
        // A destination may issue goods supplied by a different physical
        // warehouse. Only genuine full source stock is eligible; no transfer
        // date or destination stock is inferred from this fallback.
        $stocksByWarehouse = [];
        foreach ($warehouses as $warehouse) {
            $stocks = $warehouse->productStocks->keyBy('product_id');
            foreach ($stocks as $stock) {
                $stock->quantity = app(\App\Services\Inventory\CartStockReservations::class)->available($warehouse->id, $stock->product_id, (float) $stock->quantity);
            }
            $stocksByWarehouse[$warehouse->id] = $stocks;
        }
        $hasFullStock = fn ($stocks) => ! $quantities->contains(fn ($qty, $id) => ($stocks[$id]->quantity ?? 0) < $qty);
        $options = [];
        foreach ($warehouses as $warehouse) {
            $stocks = $stocksByWarehouse[$warehouse->id];
            $source = null;
            if (! $hasFullStock($stocks)) {
                $source = $warehouses->first(fn ($candidate) => $candidate->id !== $warehouse->id
                    && ! $candidate->addressPending()
                    && filled($candidate->physicalSite?->address ?? $candidate->address)
                    && $hasFullStock($stocksByWarehouse[$candidate->id]));
                if ($source) {
                    $stocks = $stocksByWarehouse[$source->id];
                } elseif ($quantities->contains(fn ($quantity, $id) => ($stocks[$id]->quantity ?? 0) < $quantity
                    && ! (isset($stocks[$id]) && ($backorders[$id] ?? false)))) {
                    continue;
                }
            }
            $hasPreorders = ! $hasFullStock($stocks);
            $stores = $warehouse->stores->filter(fn (Store $store) => $store->physical_site_id && (int) $store->physical_site_id === (int) $warehouse->physical_site_id);
            $points = $stores->isNotEmpty() ? $stores : ($warehouse->pickup_enabled ? collect([null]) : collect());
            foreach ($points as $store) {
                if (! app(PickupReadiness::class)->ready($warehouse, $store)) {
                    continue;
                }
                $site = $warehouse->physicalSite;
                $distance = app(WarehouseDistance::class)->kilometres($warehouse, $point['latitude'], $point['longitude']);
                if ($distance === null) {
                    continue;
                }
                $calendar = app(PickupReadyDate::class);
                $ready = $calendar->forPoint($warehouse, $store, $hasPreorders || $source !== null);
                if ($source) { $ready['label'] = 'Срок уточняется'; }
                $options[] = ['warehouse_id' => $warehouse->id, 'store_id' => $store?->id,
                    'warehouse_external_id' => $warehouse->external_id,
                    'warehouse_fingerprint' => hash('sha256', json_encode([$warehouse->getAttributes(), $warehouse->physicalSite?->getAttributes()])),
                    'store_fingerprint' => $store ? hash('sha256', json_encode($store->getAttributes())) : null,
                    'address_directory' => app(\App\Services\Address\FulfillmentAddress::class)->snapshot($site?->address_snapshot ?? $warehouse->address_snapshot),
                    'name' => $store?->name ?? $warehouse->name, 'address' => $warehouse->physicalSite?->address ?? $warehouse->address,
                    'hours' => $calendar->hours($ready), 'opening_hours' => $store ? $store->opening_hours : $warehouse->pickup_opening_hours,
                    'timezone' => $ready['timezone'],
                    'distance_km' => $distance,
                    'pickup_cost' => 0.0, 'has_preorders' => $hasPreorders,
                    'ready' => $ready,
                    'pickup_signature' => $calendar->signature($warehouse, $store, $ready, $hasPreorders || $source !== null, $source),
                    ...($source ? [
                        'pickup_destination' => ['warehouse_id' => $warehouse->id, 'warehouse_external_id' => $warehouse->external_id,
                            'warehouse_fingerprint' => self::fingerprint($warehouse), 'store_id' => $store?->id],
                        'source_warehouse_id' => $source->id,
                        'source_warehouse_external_id' => $source->external_id,
                        'source_warehouse_fingerprint' => self::fingerprint($source),
                        'source_warehouse_name' => $source->name,
                        'requires_source_confirmation' => true,
                    ] : []),
                    'items' => $quantities->map(fn ($quantity, $id) => ['product_id' => (int) $id, 'requested_quantity' => $quantity, 'available_quantity' => (float) ($stocksByWarehouse[$warehouse->id][$id]->quantity ?? 0),
                        ...($source ? ['source_available_quantity' => (float) $stocks[$id]->quantity] : [])])->values()->all()];
            }
        }

        $options = collect($options)->sort(fn ($a, $b) => [$a['distance_km'], $a['warehouse_id'], $a['store_id'] ?? 0]
            <=> [$b['distance_km'], $b['warehouse_id'], $b['store_id'] ?? 0]);
        if ($options->isEmpty() || $options->first()['distance_km'] > config('shipping.pickup.radius_km')) {
            return [];
        }

        return $options->take(config('shipping.pickup.limit'))->values()->all();
    }
}
