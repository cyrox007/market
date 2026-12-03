<?php

namespace App\Services\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Shipping\DeliveryTerritoryBoundary;

/** Только визуализация конфигурации, без обещания наличия SKU и итоговой цены заказа. */
class DeliveryCoverageMap
{
    public function region(string $regionId, ?int $warehouseId = null): array
    {
        $coverage = app(WarehouseCoverage::class);
        $policy = app(RegionalDeliveryPolicy::class);
        $warehouses = Warehouse::where('is_active', true)
            ->with(['physicalSite', 'deliveryProfiles.deliveryZone', 'deliveryProfiles.serviceProfile'])
            ->orderBy('id')->get();
        $names = $warehouses->pluck('name', 'id');
        $filtered = $warehouseId === null ? $warehouses : $warehouses->where('id', $warehouseId);
        $features = [];
        foreach (DeliveryTerritoryBoundary::where('region_external_id', $regionId)->orderBy('label')->get() as $boundary) {
            $destination = $coverage->destination(null, $boundary->hierarchy);
            $priorities = $policy->priorities($destination);
            $global = $policy->deliveryBlocked($destination);
            $rows = [];
            foreach ($filtered as $warehouse) {
                $excluded = $coverage->isExcluded($warehouse, $destination);
                $profile = $excluded ? null : $coverage->firstProfile($warehouse, $destination);
                // Радиус без точки дома невозможно оценить. Не окрашиваем его как недоступность.
                $needsPoint = ! $excluded && ! $profile && $warehouse->deliveryProfiles->contains(
                    fn ($p) => $p->is_active && in_array($p->coverage_type, ['radius', 'hybrid'], true)
                        && ($p->coverage_type === 'radius' || ($p->delivery_zone_id
                            ? $policy->matchingZones($destination)->contains('id', $p->delivery_zone_id)
                            : app(DirectoryCoverage::class)->matches($p->directory_territories ?? [], $destination)))
                );
                $rows[] = [
                    'warehouse_id' => $warehouse->id, 'warehouse' => $warehouse->name,
                    'status' => $excluded ? 'blocked' : ($profile ? ($profile->price_per_km > 0 ? 'address_required' : 'configured') : ($needsPoint ? 'address_required' : 'unconfigured')),
                    'profile' => $profile?->name,
                    'price' => $profile ? (float) $profile->base_price : null,
                    'per_km' => $profile ? (float) $profile->price_per_km : null,
                    'free_threshold' => $profile?->free_delivery_threshold,
                    'days_min' => $profile?->delivery_days_min, 'days_max' => $profile?->delivery_days_max,
                    'rule_sources' => $profile ? $coverage->ruleSources($profile, $destination) : [],
                    'override_fields' => $profile ? array_values(array_intersect(array_keys($profile->getDirty()), ['base_price', 'price_per_km', 'delivery_days_min', 'delivery_days_max'])) : [],
                    'rank' => $policy->rank($warehouse->id, $priorities),
                ];
            }
            $rows = collect($rows)->sortBy(fn ($row) => [$row['rank'], $row['warehouse_id']])->values();
            $candidate = $rows->first(fn ($row) => $row['status'] === 'configured' || $row['status'] === 'address_required');
            // Без настроенного приоритета не называем произвольный склад основным.
            $selected = $warehouseId !== null ? $rows->first()
                : ($candidate && $candidate['rank'] !== PHP_INT_MAX ? $candidate : null);
            $status = $global ? 'blocked' : ($selected['status'] ?? ($candidate ? 'no_priority'
                : ($rows->isNotEmpty() && $rows->every(fn ($row) => $row['status'] === 'blocked') ? 'blocked' : 'unconfigured')));
            $features[] = [
                'type' => 'Feature', 'geometry' => $boundary->geometry,
                'properties' => [
                    'id' => $boundary->external_id, 'label' => $boundary->label, 'kind' => $boundary->kind,
                    'status' => $status, 'global_block' => $global,
                    'selected' => $selected, 'directions' => $rows->all(),
                    'zones' => $policy->matchingZones($destination)->pluck('name')->all(),
                    'priorities' => collect($priorities)->map(fn ($id) => $names->get($id, '#'.$id))->all(),
                    'source' => $boundary->source, 'source_date' => $boundary->source_date->format('Y-m-d'),
                ],
            ];
        }

        return [
            'type' => 'FeatureCollection', 'features' => $features,
            'sources' => $warehouses->map(fn ($warehouse) => ['id' => $warehouse->id, 'name' => $warehouse->name])->values()->all(),
            'warehouses' => $warehouses->map(function ($warehouse) {
                $point = $warehouse->dispatchCoordinates();

                return $point ? ['id' => $warehouse->id, 'name' => $warehouse->name, ...$point] : null;
            })->filter()->values()->all(),
        ];
    }
}
