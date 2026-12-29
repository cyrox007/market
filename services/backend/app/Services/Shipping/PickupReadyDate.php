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

        // A linked pickup point on the very same physical site may share the
        // warehouse's weekly schedule when the store has no independent hours.
        // Partial schedules and legacy text are not inferred or overwritten.
        $inherits = $store && $this->inheritsWeeklySchedule($warehouse, $store);
        $inheritsZone = $inherits && $store->timezone === null && empty($storeExceptions);
        if (! $zone || ($store && $store->timezone !== $zone && ! $inheritsZone)) {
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
        $storeDays = $store ? ($inherits ? $warehouseDays : collect($storeHours)->keyBy('day')) : null;
        $warehouseDates = collect($warehouseExceptions)->keyBy('date');
        $storeDates = $store ? collect($storeExceptions)->keyBy('date') : null;
        // Bounded 31-day horizon covers prolonged holiday closures. Beyond
        // this horizon the estimate is unknown, never an invented workday.
        for ($offset = 0; $offset <= 31; $offset++) {
            $date = $now->addDays($offset);
            $warehouseDay = $warehouseDates->get($date->toDateString()) ?? $warehouseDays->get($date->dayOfWeekIso);
            // Inheritance follows the effective warehouse day, including an
            // exceptional opening, unless the store explicitly overrides it.
            $storeDay = $storeDates?->get($date->toDateString())
                ?? ($inherits ? $warehouseDay : $storeDays?->get($date->dayOfWeekIso));
            if (! $warehouseDay || ($store && ! $storeDay)) {
                return $this->uncertain($timezone);
            }
            if ($warehouseDay['is_closed'] || ($storeDay && $storeDay['is_closed'])) {
                continue;
            }

            $intervals = $this->windows($warehouseDay, $storeDay, $store !== null);
            // Display only intervals that have not ended today; a new quote
            // is required if the usable window changes on the same date.
            $available = array_values(array_filter($intervals,
                fn ($interval) => $offset !== 0 || $now->format('H:i') < $interval['closes']));
            if (! $available) {
                continue;
            }
            $kind = 'regular';
            if ($warehouseDates->has($date->toDateString()) || $storeDates?->has($date->toDateString())) {
                $ordinary = $this->windows($warehouseDays->get($date->dayOfWeekIso),
                    $storeDays?->get($date->dayOfWeekIso), $store !== null);
                $kind = $this->minutes($intervals) < $this->minutes($ordinary) ? 'shortened' : 'special';
            }

            return [
                'days_min' => $offset, 'days_max' => $offset, 'day_type' => 'calendar', 'timezone' => $zone,
                'date_min' => $date->toDateString(), 'date_max' => $date->toDateString(),
                'label' => match ($offset) { 0 => 'Сегодня', 1 => 'Завтра', default => $date->format('d.m.Y') },
                'pickup_intervals' => $available, 'pickup_schedule_kind' => $kind,
            ];
        }

        return $this->uncertain($timezone);
    }

    private function inheritsWeeklySchedule(Warehouse $warehouse, Store $store): bool
    {
        return ($store->opening_hours === null || $store->opening_hours === [])
            && blank($store->hours)
            && $warehouse->is_active && $warehouse->source_type === 'physical' && $warehouse->stock_mode === 'quantity'
            && $warehouse->id !== null && $store->is_active && $store->pickup_enabled
            && (int) $store->warehouse_id === (int) $warehouse->id
            && $warehouse->physical_site_id !== null && $store->physical_site_id !== null
            && (int) $store->physical_site_id === (int) $warehouse->physical_site_id;
    }

    /** Effective windows on one local day, respecting both known points. */
    private function windows(?array $warehouseDay, ?array $storeDay, bool $linked): array
    {
        if (! $warehouseDay || $warehouseDay['is_closed'] || ($linked && (! $storeDay || $storeDay['is_closed']))) {
            return [];
        }
        $intervals = $linked ? $this->intersection($warehouseDay['intervals'], $storeDay['intervals']) : $warehouseDay['intervals'];
        return collect($intervals)->sortBy('opens')->values()->all();
    }

    private function minutes(array $intervals): int
    {
        $toMinutes = static fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        return array_sum(array_map(static fn ($row) => $toMinutes($row['closes']) - $toMinutes($row['opens']), $intervals));
    }

    public function hours(array $ready): ?string
    {
        $intervals = $ready['pickup_intervals'] ?? null;
        return $intervals ? implode(', ', array_map(fn ($interval) => $interval['opens'].'–'.$interval['closes'], $intervals)) : null;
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
            'day_type' => 'calendar', 'timezone' => $timezone, 'label' => $label, 'requires_confirmation' => true,
            'pickup_intervals' => null, 'pickup_schedule_kind' => null];
    }

    /** Bind the visible absolute date and configured schedules to this point.
     * Relative labels can age without changing the promised date. */
    public function signature(Warehouse $warehouse, ?Store $store, array $ready, bool $hasPreorders, ?Warehouse $source = null): string
    {
        return hash_hmac('sha256', 'pickup-ready:'.json_encode([
            'warehouse' => (int) $warehouse->id, 'store' => $store?->id,
            'warehouse_schedule' => $warehouse->pickup_opening_hours, 'warehouse_timezone' => $warehouse->pickup_timezone,
            'warehouse_exceptions' => $warehouse->pickup_opening_exceptions,
            'store_exceptions' => $store?->opening_exceptions,
            'store_schedule' => $store?->opening_hours, 'store_timezone' => $store?->timezone,
            'address' => $warehouse->physicalSite?->address ?? $warehouse->address, 'hours' => $store?->hours,
            'date_min' => $ready['date_min'], 'date_max' => $ready['date_max'], 'timezone' => $ready['timezone'],
            'pickup_intervals' => $ready['pickup_intervals'] ?? null, 'pickup_schedule_kind' => $ready['pickup_schedule_kind'] ?? null,
            'confirmation' => (bool) ($ready['requires_confirmation'] ?? false), 'preorder' => $hasPreorders,
            ...($source ? ['source_id' => $source->id, 'source_fingerprint' => WarehousePickup::fingerprint($source)] : []),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }
}
