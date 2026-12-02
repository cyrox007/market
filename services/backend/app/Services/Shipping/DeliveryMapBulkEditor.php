<?php

namespace App\Services\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Shipping\DeliveryTerritoryBoundary;
use App\Models\Shipping\WarehouseDeliveryProfile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Административное изменение существующего направления; расчёт остаётся в WarehouseCoverage. */
class DeliveryMapBulkEditor
{
    private const FIELDS = ['base_price', 'price_per_km', 'delivery_days_min', 'delivery_days_max'];

    public function preview(array $input): array
    {
        $plan = $this->plan($input, false);

        return ['rows' => $plan['rows'], 'token' => $plan['token'], 'profile' => $plan['profile']->name];
    }

    public function apply(array $input, string $token): array
    {
        return DB::transaction(function () use ($input, $token): array {
            $plan = $this->plan($input, true);
            if (! hash_equals($plan['token'], $token)) {
                $this->invalid('Настройки изменились после предпросмотра. Повторите проверку.');
            }
            $profile = $plan['profile'];
            $profile->territory_overrides = $plan['rules'];
            $profile->save();

            return ['count' => count($plan['rows']), 'profile' => $profile->name];
        }, 3);
    }

    private function plan(array $input, bool $lock): array
    {
        $data = Validator::make($input, [
            'region' => 'required|string|max:128',
            'warehouse' => 'required|integer',
            'profile' => 'required|integer',
            'territories' => 'required|array|min:1|max:50',
            'territories.*' => 'required|string|max:128|distinct',
            'mode' => 'required|in:override,disabled,inherit',
            'base_price' => 'nullable|numeric|min:0|max:99999999',
            'price_per_km' => 'nullable|numeric|min:0|max:999999',
            'delivery_days_min' => 'nullable|integer|min:0|max:3650',
            'delivery_days_max' => 'nullable|integer|min:0|max:3650',
        ])->validate();
        $ids = $data['territories'];
        sort($ids, SORT_STRING);
        $fields = [];
        if ($data['mode'] === 'override') {
            foreach (self::FIELDS as $field) {
                if (isset($data[$field]) && $data[$field] !== '') {
                    $fields[$field] = str_starts_with($field, 'delivery_days') ? (int) $data[$field] : (float) $data[$field];
                }
            }
            if ($fields === []) {
                $this->invalid('Укажите хотя бы один изменяемый параметр.');
            }
        }

        $warehouseQuery = Warehouse::whereKey($data['warehouse'])->where('is_active', true);
        $warehouse = ($lock ? $warehouseQuery->lockForUpdate() : $warehouseQuery)->first();
        if (! $warehouse) {
            $this->invalid('Выберите действующий склад.');
        }
        $query = $warehouse->deliveryProfiles()->orderBy('id');
        $profiles = ($lock ? $query->lockForUpdate() : $query)->get();
        if ($lock) {
            // До вычисления предпросмотра перечитываем связанные параметры под блокировкой.
            foreach ($profiles as $row) {
                foreach (['deliveryZone' => 'delivery_zone_id', 'serviceProfile' => 'delivery_service_profile_id'] as $relation => $key) {
                    $row->setRelation($relation, $row->{$key} === null ? null : $row->{$relation}()->lockForUpdate()->first());
                }
            }
        } else {
            $profiles->load(['deliveryZone', 'serviceProfile']);
        }
        $warehouse->setRelation('deliveryProfiles', $profiles);
        $profile = $profiles->firstWhere('id', (int) $data['profile']);
        if (! $profile || ! $profile->is_active || ! in_array($profile->coverage_type, ['locations', 'hybrid'], true)
            || ($profile->delivery_zone_id !== null && ! $profile->deliveryZone?->is_active)) {
            $this->invalid('Выберите активное территориальное направление этого склада.');
        }

        $base = $profile->delivery_zone_id === null ? $profile->directory_territories : $profile->deliveryZone->directory_territories;
        $query = DeliveryTerritoryBoundary::where('region_external_id', $data['region'])->whereIn('external_id', $ids)->orderBy('external_id');
        $boundaries = ($lock ? $query->lockForUpdate() : $query)->get();
        if ($boundaries->count() !== count($ids)) {
            $this->invalid('Некоторые территории отсутствуют в импортированном регионе. Обновите карту.');
        }
        $directory = app(DirectoryCoverage::class);
        $coverage = app(WarehouseCoverage::class);
        $verified = $directory->verify(array_map(fn ($id) => ['region_id' => $data['region'], 'municipality_id' => $id], $ids));
        $verified = collect($verified)->keyBy('externalId');
        $destinations = [];
        foreach ($ids as $id) {
            $snapshot = app(\App\Services\Address\AddressDirectoryClient::class)->hierarchy($id);
            $destination = $coverage->destination(null, $snapshot);
            if (! $directory->matches($base ?? [], $destination)) {
                $this->invalid('Территория '.$verified[$id]['label'].' не входит в базовое покрытие выбранного направления.');
            }
            $destinations[$id] = $destination;
        }

        // Разделяем групповые правила только для выбранных ID. Соседние и дочерние
        // исключения не удаляются. Пустые поля означают «не менять», а не обнуление.
        $rules = [];
        $existing = [];
        foreach ($profile->territory_overrides ?? [] as $rule) {
            $remaining = [];
            foreach ($rule['territories'] as $territory) {
                $id = $territory['externalId'];
                if (in_array($id, $ids, true)) {
                    $existing[$id] = array_diff_key($rule, ['territories' => true]);
                } else {
                    $remaining[] = $territory;
                }
            }
            if ($remaining !== []) {
                $rules[] = [...$rule, 'territories' => $remaining];
            }
        }
        $next = [];
        foreach ($ids as $id) {
            if ($data['mode'] === 'inherit') {
                continue;
            }
            $rule = $data['mode'] === 'disabled' ? ['mode' => 'disabled']
                : ['mode' => 'override', ...array_intersect_key($existing[$id] ?? [], array_flip(self::FIELDS)), ...$fields];
            // Одинаковые параметры можно хранить одним правилом на группу.
            $key = json_encode($rule, JSON_THROW_ON_ERROR);
            $next[$key] ??= [...$rule, 'territories' => []];
            $next[$key]['territories'][] = $verified[$id];
        }
        $candidate = clone $profile;
        $candidate->territory_overrides = [...$rules, ...array_values($next)];
        $candidate->territory_overrides = $coverage->validateOverrides($candidate);
        $afterWarehouse = clone $warehouse;
        $afterWarehouse->setRelation('deliveryProfiles', $profiles->map(fn ($row) => $row->id === $profile->id ? $candidate : $row));
        $rows = [];
        foreach ($ids as $id) {
            $destination = $destinations[$id];
            $rows[] = [
                'id' => $id, 'label' => $verified[$id]['label'],
                'before' => $this->summary($warehouse, $profile, $destination),
                'after' => $this->summary($afterWarehouse, $candidate, $destination),
                'had_rule' => isset($existing[$id]),
            ];
        }
        $fingerprint = app(DeliveryProfileFingerprint::class);
        $token = hash_hmac('sha256', json_encode([
            auth()->id(), $data['region'], $warehouse->getAttributes(), $profile->id,
            $ids, $data['mode'], $fields, $candidate->territory_overrides, $rows,
            $profiles->map(fn ($row) => $fingerprint->make($row, $lock))->all(),
            $boundaries->map(fn ($row) => $row->getAttributes())->all(),
            Cache::get('fulfillment_revision', ''),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return ['profile' => $profile, 'rules' => $candidate->territory_overrides, 'rows' => $rows, 'token' => $token];
    }

    private function summary(Warehouse $warehouse, WarehouseDeliveryProfile $profile, array $destination): array
    {
        $coverage = app(WarehouseCoverage::class);
        $blocked = $coverage->isExcluded($warehouse, $destination);
        $effective = $coverage->effectiveProfile($profile, $destination);
        $selected = $blocked ? null : $coverage->firstProfile($warehouse, $destination);

        return [
            'status' => $blocked ? 'blocked' : ($selected && (float) $selected->price_per_km === 0.0 ? 'configured' : 'address_required_or_unconfigured'),
            'profile' => $selected?->name,
            'selected_profile_id' => $selected?->id,
            'price' => $effective ? (float) $effective->base_price : null,
            'per_km' => $effective ? (float) $effective->price_per_km : null,
            'days_min' => $effective?->delivery_days_min,
            'days_max' => $effective?->delivery_days_max,
            'other_profile' => $selected !== null && $selected->id !== $profile->id,
        ];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['territories' => $message]);
    }
}
