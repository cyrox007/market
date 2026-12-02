<?php

namespace App\Services\Shipping;

use App\Models\Shipping\DeliveryZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** Единая политика выбора зоны и приоритета источников для всех расчётов. */
class RegionalDeliveryPolicy
{
    private ?Collection $zones = null;
    private ?string $revision = null;

    public function matchingZones(array $destination): Collection
    {
        $revision = (string) Cache::get('fulfillment_revision', '');
        if ($this->zones === null || $revision !== $this->revision) {
            $this->zones = DeliveryZone::query()->where('is_active', true)->get();
            $this->revision = $revision;
        }
        $coverage = app(DirectoryCoverage::class);

        return $this->zones->map(function (DeliveryZone $zone) use ($destination, $coverage): array {
            $specificity = $coverage->specificity($zone->directory_territories, $destination);

            return ['zone' => $zone, 'specificity' => $specificity];
        })->filter(fn (array $row): bool => $row['specificity'] > 0)
            ->sortBy(fn (array $row): array => [-$row['specificity'], $row['zone']->priority, $row['zone']->id])
            ->pluck('zone')->values();
    }

    /** Явный глобальный запрет не является отсутствием тарифа. */
    public function deliveryBlocked(array $destination, bool $lock = false): bool
    {
        $zones = $lock
            ? DeliveryZone::query()->where('is_active', true)->where('blocks_delivery', true)->orderBy('id')->lockForUpdate()->get()
            : $this->matchingZones($destination)->where('blocks_delivery', true);

        return $zones->contains(fn (DeliveryZone $zone): bool => app(DirectoryCoverage::class)->matches($zone->directory_territories, $destination));
    }

    /** Пустой список города наследует порядок подходящего региона. */
    public function priorities(array $destination): array
    {
        $zone = $this->matchingZones($destination)->first(fn (DeliveryZone $zone): bool => ! empty($zone->warehouse_priorities));

        return array_map('intval', array_column($zone?->warehouse_priorities ?? [], 'warehouse_id'));
    }

    public function rank(int $warehouseId, array $priorities): int
    {
        $rank = array_search($warehouseId, $priorities, true);

        return $rank === false ? PHP_INT_MAX : $rank;
    }

    /** В рамках настроенной зоны физический запас предшествует поставке. */
    public function sourceScore(array $option, array $priorities): array
    {
        return [
            (int) ($option['has_preorders'] ?? false),
            (int) (($option['stock_mode'] ?? null) === 'availability'
                || collect($option['warehouse_allocations'] ?? [])->contains('stock_mode', 'availability')),
            $this->rank((int) $option['warehouse_id'], $priorities),
            $option['distance_km'] ?? PHP_INT_MAX,
            $option['total_fulfillment_cost'] ?? $option['base_price'] ?? PHP_INT_MAX,
            $option['delivery_days_max'] ?? PHP_INT_MAX,
            (int) $option['warehouse_id'],
        ];
    }
}
