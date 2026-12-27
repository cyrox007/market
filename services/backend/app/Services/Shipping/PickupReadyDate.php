<?php

namespace App\Services\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Page\Store;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** An estimated first collection day, never a bookable appointment. */
final class PickupReadyDate
{
    public function __construct(private StoreOpeningHours $openingHours) {}

    public function forPoint(Warehouse $warehouse, ?Store $store, bool $hasPreorders): array
    {
        $zone = $warehouse->pickup_timezone;
        $warehouseHours = $warehouse->pickup_opening_hours;
        $storeHours = $store?->opening_hours;
        $warehouseExceptions = $warehouse->pickup_opening_exceptions;
        $storeExceptions = $store?->opening_exceptions;
        $timezone = $zone && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'Europe/Moscow';

        if ($hasPreorders) {
            return $this->uncertain($timezone, 'Срок поставки уточняется');
        }

        // Linked stores issue stock from their physical warehouse. A known
        // collection window must satisfy both configured schedules; a missing
        // day/graph is unknown, not an implicitly open or closed day.
        if (! $zone || ($store && $store->timezone !== $zone)) {
            return $this->uncertain($timezone);
        }

        try {
            $this->openingHours->validate($warehouseHours, $zone, $warehouseExceptions);
            if ($store) {
                $this->openingHours->validate($storeHours, $zone, $storeExceptions);
            }
        } catch (ValidationException) {
            return $this->uncertain($timezone);
        }

        $now = CarbonImmutable::now($zone);
        $warehouseDays = collect($warehouseHours)->keyBy('day');
        $storeDays = $store ? collect($storeHours)->keyBy('day') : null;
        $warehouseDates = collect($warehouseExceptions)->keyBy('date');
        $storeDates = $store ? collect($storeExceptions)->keyBy('date') : null;
        // Bounded 31-day horizon covers prolonged holiday closures. Beyond
        // this horizon the estimate is unknown, never an invented workday.
        for ($offset = 0; $offset <= 31; $offset++) {
            $date = $now->addDays($offset);
            $warehouseDay = $warehouseDates->get($date->toDateString()) ?? $warehouseDays->get($date->dayOfWeekIso);
            $storeDay = $storeDates?->get($date->toDateString()) ?? $storeDays?->get($date->dayOfWeekIso);
            if (! $warehouseDay || ($store && ! $storeDay)) {
                return $this->uncertain($timezone);
            }
            if ($warehouseDay['is_closed'] || ($storeDay && $storeDay['is_closed'])) {
                continue;
            }

            // Validated, local same-day intervals. Intersect the actual
            // windows where a linked store issues from this warehouse.
            $intervals = $warehouseDay['intervals'];
            if ($storeDay) {
                $intervals = $this->intersection($intervals, $storeDay['intervals']);
            }
            foreach ($intervals as $interval) {
                // Before opening, collection can still be later today; at
                // the closing instant that interval is no longer available.
                if ($offset === 0 && $now->format('H:i') >= $interval['closes']) {
                    continue;
                }

                return [
                    'days_min' => $offset, 'days_max' => $offset, 'day_type' => 'calendar', 'timezone' => $zone,
                    'date_min' => $date->toDateString(), 'date_max' => $date->toDateString(),
                    'label' => match ($offset) { 0 => 'Сегодня', 1 => 'Завтра', default => $date->format('d.m.Y') },
                ];
            }
        }

        return $this->uncertain($timezone);
    }

    private function intersection(array $warehouse, array $store): array
    {
        $result = [];
        foreach ($warehouse as $a) {
            foreach ($store as $b) {
                $opens = max($a['opens'], $b['opens']);
                $closes = min($a['closes'], $b['closes']);
                if ($opens < $closes) {
                    $result[] = ['opens' => $opens, 'closes' => $closes];
                }
            }
        }
        return $result;
    }

    private function uncertain(string $timezone, string $label = 'Срок уточняется'): array
    {
        return ['days_min' => null, 'days_max' => null, 'date_min' => null, 'date_max' => null,
            'day_type' => 'calendar', 'timezone' => $timezone, 'label' => $label, 'requires_confirmation' => true];
    }

    /** Bind the visible absolute date and configured schedules to this point.
     * Relative labels can age without changing the promised date. */
    public function signature(Warehouse $warehouse, ?Store $store, array $ready, bool $hasPreorders): string
    {
        return hash_hmac('sha256', 'pickup-ready:'.json_encode([
            'warehouse' => (int) $warehouse->id, 'store' => $store?->id,
            'warehouse_schedule' => $warehouse->pickup_opening_hours, 'warehouse_timezone' => $warehouse->pickup_timezone,
            'warehouse_exceptions' => $warehouse->pickup_opening_exceptions,
            'store_exceptions' => $store?->opening_exceptions,
            'store_schedule' => $store?->opening_hours, 'store_timezone' => $store?->timezone,
            'address' => $warehouse->physicalSite?->address ?? $warehouse->address, 'hours' => $store?->hours,
            'date_min' => $ready['date_min'], 'date_max' => $ready['date_max'], 'timezone' => $ready['timezone'],
            'confirmation' => (bool) ($ready['requires_confirmation'] ?? false), 'preorder' => $hasPreorders,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }
}
