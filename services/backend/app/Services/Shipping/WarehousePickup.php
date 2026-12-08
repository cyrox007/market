<?php

namespace App\Services\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Page\Store;
use App\Services\Address\AddressDirectoryClient;
use App\Services\Address\AddressHierarchy;
use App\Services\Address\BuildingCoordinates;

class WarehousePickup
{
    /** Точка покупателя по объекту справочника: дом или центр населённого пункта. */
    public function customerPoint(string $directoryExternalId): ?array
    {
        $snapshot = app(AddressDirectoryClient::class)->hierarchy($directoryExternalId);

        return app(BuildingCoordinates::class)->find($snapshot) ?? $this->localityPoint($snapshot);
    }

    public function localityPoint(array $snapshot): ?array
    {
        $target = $snapshot['target'] ?? [];
        $locality = AddressHierarchy::isLocality($target) ? $target : AddressHierarchy::locality($snapshot);
        $centre = $locality ? app(BuildingCoordinates::class)->centre($locality) : null;

        return $centre ? ['latitude' => $centre[0], 'longitude' => $centre[1]] : null;
    }

    public function select(int $warehouseId, ?int $storeId, array $lines, ?array $point): array
    {
        $lines = app(FulfillmentLines::class)->resolve($lines);
        $option = collect($this->options($lines, $point))->first(fn ($row) => $row['warehouse_id'] === $warehouseId && $row['store_id'] === $storeId);
        if (! $option) {
            throw \Illuminate\Validation\ValidationException::withMessages(['warehouse_id' => 'Точка самовывоза недоступна или недостаточно остатков.']);
        }

        return [...$option, 'mode' => 'pickup', 'stock_mode' => 'quantity', 'profile_id' => null,
            'delivery_cost' => 0.0, 'assembly_cost' => 0.0, 'base_price' => 0.0,
            'delivery_days_min' => $option['ready']['days_min'], 'delivery_days_max' => $option['ready']['days_max'],
            'items' => collect($option['items'])->map(fn ($item) => [
                'product_id' => $item['product_id'], 'quantity' => $item['requested_quantity'],
                'preorder_quantity' => max(0, (int) $item['requested_quantity'] - (int) floor($item['available_quantity'])),
            ])->values()->all()];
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
            ->where(fn ($q) => $q->where('pickup_enabled', true)->orWhereHas('stores', fn ($s) => $s->where('is_active', true)->where('pickup_enabled', true)))
            ->with(['physicalSite', 'stores' => fn ($s) => $s->where('is_active', true)->where('pickup_enabled', true),
                'productStocks' => fn ($s) => $s->whereIn('product_id', $quantities->keys())])->get();
        $options = [];
        foreach ($warehouses as $warehouse) {
            $stocks = $warehouse->productStocks->keyBy('product_id');
            foreach ($stocks as $stock) {
                $stock->quantity = app(\App\Services\Inventory\CartStockReservations::class)->available($warehouse->id, $stock->product_id, (float) $stock->quantity);
            }
            if ($quantities->contains(fn ($quantity, $id) => ($stocks[$id]->quantity ?? 0) < $quantity && ! (isset($stocks[$id]) && ($backorders[$id] ?? false)))) {
                continue;
            }
            $hasPreorders = $quantities->contains(fn ($qty, $id) => ($stocks[$id]->quantity ?? 0) < $qty);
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
                $options[] = ['warehouse_id' => $warehouse->id, 'store_id' => $store?->id,
                    'warehouse_external_id' => $warehouse->external_id,
                    'warehouse_fingerprint' => hash('sha256', json_encode([$warehouse->getAttributes(), $warehouse->physicalSite?->getAttributes()])),
                    'store_fingerprint' => $store ? hash('sha256', json_encode($store->getAttributes())) : null,
                    'address_directory' => app(\App\Services\Address\FulfillmentAddress::class)->snapshot($site?->address_snapshot ?? $warehouse->address_snapshot),
                    'name' => $store?->name ?? $warehouse->name, 'address' => $warehouse->physicalSite?->address ?? $warehouse->address,
                    'hours' => $store?->hours, 'opening_hours' => $store?->opening_hours,
                    'timezone' => $store?->timezone ?? 'Europe/Moscow',
                    'distance_km' => $distance,
                    'pickup_cost' => 0.0, 'has_preorders' => $hasPreorders,
                    'ready' => $hasPreorders ? ['days_min' => null, 'days_max' => null, 'date_min' => null, 'date_max' => null,
                        'day_type' => 'calendar', 'timezone' => 'Europe/Moscow', 'label' => 'Срок поставки уточняется', 'requires_confirmation' => true]
                        : app(FulfillmentDates::class)->range((int) $warehouse->processing_days_min, max((int) $warehouse->processing_days_min, (int) $warehouse->processing_days_max)),
                    'items' => $quantities->map(fn ($quantity, $id) => ['product_id' => (int) $id, 'requested_quantity' => $quantity, 'available_quantity' => (float) $stocks[$id]->quantity])->values()->all()];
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
