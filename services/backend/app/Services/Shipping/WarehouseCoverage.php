<?php

namespace App\Services\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Shipping\ShippingLocation;
use App\Models\Shipping\WarehouseDeliveryProfile;

/** The same coverage predicate is used by stock, catalog ranking and delivery quotes. */
class WarehouseCoverage
{
    public function destination(?ShippingLocation $location = null, ?array $snapshot = null, ?array $point = null): array
    {
        $path = $snapshot['path'] ?? [];
        $target = $snapshot['target'] ?? [];
        if (in_array($target['kind'] ?? null, ['region', 'area', 'municipality', 'settlement', 'locality'], true)
            && ! collect($path)->contains('externalId', $target['externalId'] ?? null)) {
            $path[] = $target;
        }
        $ids = $location?->getAncestorsIds() ?? [];
        if (! $snapshot && $location) {
            $nodes = ShippingLocation::whereIn('id', $ids)->get()->keyBy('id');
            foreach (array_reverse($ids) as $id) {
                $node = $nodes->get($id);
                if (! $node) { continue; }
                if (filled($node->code)) {
                    $path[] = ['kind' => $node->type, 'externalId' => (string) $node->code, 'kladrCode' => (string) $node->code];
                }
            }
        }

        return ['path' => $path, 'municipalPath' => \App\Services\Address\AddressHierarchy::municipalPath($snapshot ?? []),
            'external_id' => $target['externalId'] ?? $snapshot['external_id'] ?? null,
            'target_kind' => \App\Services\Address\AddressHierarchy::isLocality($target) ? 'locality' : ($snapshot['target_kind'] ?? $target['kind'] ?? collect($path)->last()['kind'] ?? null),
            'location_ids' => $ids, 'point' => $point,
            'specified' => $location !== null || $snapshot !== null || $point !== null];
    }

    public function profileMatches(WarehouseDeliveryProfile $profile, Warehouse $warehouse, array $destination): bool
    {
        if (! $warehouse->is_active || ! $profile->is_active || $profile->effectiveServiceTariffs() === null || ! empty($profile->constraints)
            || $this->isExcluded($warehouse, $destination)) {
            return false;
        }
        return $this->baseMatches($profile, $warehouse, $destination);
    }

    private function baseMatches(WarehouseDeliveryProfile $profile, Warehouse $warehouse, array $destination): bool
    {
        $territory = $profile->delivery_zone_id === null
            ? app(DirectoryCoverage::class)->matches($profile->directory_territories ?? [], $destination)
            : app(RegionalDeliveryPolicy::class)->matchingZones($destination)->contains('id', $profile->delivery_zone_id);
        $point = $destination['point'] ?? null;
        $distance = $point ? app(WarehouseDistance::class)->kilometres($warehouse, $point['latitude'], $point['longitude']) : null;
        $radius = $distance !== null && $profile->radius_km !== null && $distance <= (float) $profile->radius_km;

        return match ($profile->coverage_type) {
            'locations' => $territory,
            'radius' => $radius,
            'hybrid' => $territory && $radius,
            default => false,
        };
    }

    /** Сначала наиболее конкретная общая зона, затем прежний порядок профилей. */
    public function orderedProfiles(Warehouse $warehouse, array $destination): \Illuminate\Support\Collection
    {
        $zones = app(RegionalDeliveryPolicy::class)->matchingZones($destination)->pluck('id')->all();

        if ($this->isExcluded($warehouse, $destination)) {
            return collect();
        }

        return $warehouse->deliveryProfiles->sortBy(function (WarehouseDeliveryProfile $profile) use ($zones): array {
            $rank = array_search($profile->delivery_zone_id, $zones, true);

            return [$rank === false ? PHP_INT_MAX : $rank, $profile->priority, $profile->id];
        })->map(fn (WarehouseDeliveryProfile $profile) => $this->effectiveProfile($profile, $destination))
            ->filter()->values();
    }

    /** Запрет направления блокирует также fallback этого склада; глобальный запрет — все склады. */
    public function isExcluded(Warehouse $warehouse, array $destination, bool $lock = false): bool
    {
        if (app(RegionalDeliveryPolicy::class)->deliveryBlocked($destination, $lock)) {
            return true;
        }

        $profiles = $lock ? $warehouse->deliveryProfiles()->orderBy('id')->lockForUpdate()->get() : $warehouse->deliveryProfiles;
        return $profiles->contains(function (WarehouseDeliveryProfile $profile) use ($destination, $lock): bool {
            if (! $profile->is_active || ! collect($this->matchingOverrides($profile, $destination))->contains('mode', 'disabled')) {
                return false;
            }
            // Запрещённая территория не становится допустимой при выходе за радиус.
            $zone = $profile->delivery_zone_id === null ? null : ($lock ? $profile->deliveryZone()->lockForUpdate()->first() : $profile->deliveryZone);
            $base = $profile->delivery_zone_id === null ? $profile->directory_territories : $zone?->directory_territories;

            return ($profile->delivery_zone_id === null || $zone?->is_active)
                && app(DirectoryCoverage::class)->matches($base ?? [], $destination);
        });
    }

    /** Повторная проверка запретов для сохранённой географии заказа, в том числе other_region. */
    public function assertOrderDeliveryAllowed(Warehouse $warehouse, array $quote): void
    {
        if (($quote['mode'] ?? null) === 'pickup' || empty($quote['address_directory']['path'])) {
            return;
        }
        $destination = $this->destination(null, $quote['address_directory']);
        if ($this->isExcluded($warehouse, $destination, lock: true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['delivery' => 'Территория исключена из доставки. Пересчитайте заказ.']);
        }
    }

    private function matchingOverrides(WarehouseDeliveryProfile $profile, array $destination): array
    {
        $coverage = app(DirectoryCoverage::class);

        return collect($profile->territory_overrides ?? [])->map(fn (array $rule): array => [
            ...$rule, 'specificity' => $coverage->specificity($rule['territories'], $destination),
        ])->filter(fn (array $rule): bool => $rule['specificity'] > 0)
            ->sortBy('specificity')->values()->all();
    }

    /** Источник каждого параметра для административной диагностики. */
    public function ruleSources(WarehouseDeliveryProfile $profile, array $destination): array
    {
        $fields = ['base_price', 'price_per_km', 'delivery_days_min', 'delivery_days_max'];
        $sources = array_fill_keys($fields, 'Базовый профиль: '.$profile->name);
        foreach ($this->matchingOverrides($profile, $destination) as $rule) {
            if ($rule['mode'] !== 'override') { continue; }
            $labels = collect($rule['territories'])->filter(fn ($territory) => app(DirectoryCoverage::class)->matches([$territory], $destination))
                ->pluck('label')->implode(', ');
            foreach ($fields as $field) {
                if (isset($rule[$field])) { $sources[$field] = 'Исключение: '.$labels; }
            }
        }

        return $sources;
    }

    /** Применяем только непустые значения. Клон используется для расчёта, а не сохранения. */
    public function effectiveProfile(WarehouseDeliveryProfile $profile, array $destination): ?WarehouseDeliveryProfile
    {
        $rules = $this->matchingOverrides($profile, $destination);
        if (! $rules) {
            return $profile;
        }
        $effective = clone $profile;
        foreach ($rules as $rule) {
            if ($rule['mode'] === 'disabled') {
                return null;
            }
            foreach (['base_price', 'price_per_km', 'delivery_days_min', 'delivery_days_max'] as $field) {
                if (isset($rule[$field])) {
                    $effective->{$field} = $rule[$field];
                }
            }
        }

        // Не обещаем невозможный диапазон, если наследуемые настройки конфликтуют.
        return $effective->delivery_days_max < $effective->delivery_days_min ? null : $effective;
    }

    /** Проверяем географию и значения при сохранении; не сохраняем неподтверждённые ID. */
    public function validateOverrides(WarehouseDeliveryProfile $profile): array
    {
        $rules = $profile->territory_overrides ?? [];
        if ($rules === []) {
            return [];
        }
        $data = \Illuminate\Support\Facades\Validator::make(['rules' => $rules], [
            'rules' => 'array|max:200',
            'rules.*.mode' => 'required|in:override,disabled',
            'rules.*.territories' => 'required|array|min:1|max:200',
            'rules.*.base_price' => 'nullable|numeric|min:0|max:99999999',
            'rules.*.price_per_km' => 'nullable|numeric|min:0|max:999999',
            'rules.*.delivery_days_min' => 'nullable|integer|min:0|max:3650',
            'rules.*.delivery_days_max' => 'nullable|integer|min:0|max:3650',
        ])->validate()['rules'];
        if (! in_array($profile->coverage_type, ['locations', 'hybrid'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['territory_overrides' => 'Исключения настраиваются для территориального покрытия.']);
        }
        $coverage = app(DirectoryCoverage::class);
        $base = $profile->delivery_zone_id !== null
            ? $profile->deliveryZone()->first()?->directory_territories ?? []
            : $profile->directory_territories ?? [];
        $seen = [];
        $destinations = [];
        $verified = [];
        foreach ($data as $rule) {
            $territories = $coverage->verify($rule['territories']);
            foreach ($territories as $territory) {
                $id = $territory['externalId'];
                $snapshot = app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy($id);
                $destination = $this->destination(null, $snapshot);
                if (isset($seen[$id]) || ! $coverage->matches($base, $destination)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['territory_overrides' => 'Территория исключения должна входить в основное покрытие и не повторяться.']);
                }
                $seen[$id] = true;
                $destinations[] = $destination;
            }
            $row = ['mode' => $rule['mode'], 'territories' => $territories];
            if ($rule['mode'] === 'override') {
                foreach (['base_price', 'price_per_km', 'delivery_days_min', 'delivery_days_max'] as $field) {
                    if (isset($rule[$field]) && $rule[$field] !== '') {
                        $row[$field] = str_starts_with($field, 'delivery_days') ? (int) $rule[$field] : (float) $rule[$field];
                    }
                }
            }
            $verified[] = $row;
        }
        $candidate = clone $profile;
        $candidate->territory_overrides = $verified;
        foreach ($destinations as $destination) {
            $matches = $this->matchingOverrides($candidate, $destination);
            if (! collect($matches)->contains('mode', 'disabled') && $this->effectiveProfile($candidate, $destination) === null) {
                throw \Illuminate\Validation\ValidationException::withMessages(['territory_overrides' => 'Итоговый максимальный срок не может быть меньше минимального.']);
            }
        }

        return $verified;
    }

    public function firstProfile(Warehouse $warehouse, array $destination): ?WarehouseDeliveryProfile
    {
        return $this->orderedProfiles($warehouse, $destination)
            ->first(fn ($profile) => $this->profileMatches($profile, $warehouse, $destination));
    }
}
