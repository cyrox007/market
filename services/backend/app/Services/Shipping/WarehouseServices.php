<?php

namespace App\Services\Shipping;

use App\Models\Shipping\AdditionalService;
use App\Models\Shipping\DeliveryHandlingType;
use App\Models\Shipping\WarehouseDeliveryProfile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WarehouseServices
{
    public function options(WarehouseDeliveryProfile $profile, ?int $weightUnits = null): array
    {
        if ($profile->service_tariffs === null) {
            throw ValidationException::withMessages(['services' => 'Сохраните тарифы услуг в профиле склада. Старый расчёт по локации отключён.']);
        }
        $tariffs = $this->validateTariffs($profile->service_tariffs);
        $handling = DeliveryHandlingType::where('is_active', true)->whereIn('id', array_column($tariffs['handling'] ?? [], 'id'))->get()->keyBy('id');
        $additional = AdditionalService::where('is_active', true)->where('price_type', 'fixed')
            ->whereIn('id', array_column($tariffs['additional'] ?? [], 'id'))->get()->keyBy('id');

        return [
            'assembly' => ['available' => isset($tariffs['assembly_price']), 'required' => (bool) ($tariffs['requires_assembly'] ?? false),
                'price' => isset($tariffs['assembly_price']) ? (float) $tariffs['assembly_price'] : null,
                'days' => isset($tariffs['assembly_days']) ? (int) $tariffs['assembly_days'] : null],
            'handling_weight_unavailable' => $weightUnits === null && collect($tariffs['handling'] ?? [])
                ->contains(fn ($rate) => isset($handling[$rate['id']], $rate['weight_limit_kg'])),
            'handling' => collect($tariffs['handling'] ?? [])->filter(fn ($rate) => isset($handling[$rate['id']])
                && (! isset($rate['weight_limit_kg']) || $weightUnits !== null))->map(fn ($rate) => [
                ...$this->optionRate($rate, $weightUnits), 'name' => $handling[$rate['id']]->name, 'code' => $handling[$rate['id']]->code,
                'requires_floor' => $handling[$rate['id']]->requires_floor, 'max_floor' => $handling[$rate['id']]->max_floor,
                'requires_elevator' => $handling[$rate['id']]->requires_elevator,
            ])->values()->all(),
            'additional' => collect($tariffs['additional'] ?? [])->filter(fn ($rate) => isset($additional[$rate['id']]))->map(fn ($rate) => [
                'id' => (int) $rate['id'], 'name' => $additional[$rate['id']]->name, 'price' => (float) $rate['price'], 'price_type' => 'fixed',
            ])->values()->all(),
        ];
    }

    /** Only services available at every source can be selected for the whole order. */
    public function combineOptions(array $sources): array
    {
        $allAssembly = collect($sources)->every(fn ($s) => $s['assembly']['available']);
        $result = ['assembly' => [
            'available' => $allAssembly,
            'required' => collect($sources)->contains(fn ($s) => $s['assembly']['required']),
            'price' => $allAssembly ? round(collect($sources)->sum(fn ($s) => $s['assembly']['price']), 2) : null,
            'days' => collect($sources)->max(fn ($s) => $s['assembly']['days']),
        ], 'handling' => [], 'additional' => [], 'handling_weight_unavailable' => collect($sources)->contains(fn ($s) => ! empty($s['handling_weight_unavailable']))];
        foreach (['handling', 'additional'] as $kind) {
            foreach ($sources[0][$kind] ?? [] as $option) {
                $rates = collect($sources)->map(fn ($s) => collect($s[$kind])->firstWhere('id', $option['id']));
                if ($rates->contains(null)) { continue; }
                if ($kind === 'additional') {
                    $option['price'] = round($rates->sum('price'), 2);
                } else {
                    foreach (['base_price', 'elevator_price', 'first_floor_price', 'next_floor_price'] as $key) {
                        unset($option[$key]);
                        if ($rates->every(fn ($r) => isset($r[$key]))) { $option[$key] = round($rates->sum($key), 2); }
                    }
                    $floors = [];
                    foreach ($rates->first()['floor_prices'] ?? [] as $floor) {
                        $prices = $rates->map(fn ($r) => collect($r['floor_prices'] ?? [])->firstWhere('floor', $floor['floor']));
                        if (! $prices->contains(null)) { $floors[] = ['floor' => $floor['floor'], 'price' => round($prices->sum('price'), 2)]; }
                    }
                    $option['floor_prices'] = $floors;
                }
                $result[$kind][] = $option;
            }
        }
        return $result;
    }

    public function validateTariffs(array $tariffs): array
    {
        return Validator::make($tariffs, [
            'requires_assembly' => 'sometimes|boolean',
            'assembly_price' => 'nullable|numeric|min:0|max:999999999.99',
            'assembly_days' => 'nullable|integer|min:0|max:3650',
            'handling' => 'sometimes|array|max:100',
            'handling.*' => 'array:id,base_price,elevator_price,floor_prices,first_floor_price,next_floor_price,weight_limit_kg,weight_up_to_price,weight_over_price',
            'handling.*.first_floor_price' => 'nullable|numeric|min:0|max:999999999.99',
            'handling.*.next_floor_price' => 'nullable|numeric|min:0|max:999999999.99',
            'handling.*.weight_limit_kg' => 'nullable|numeric|min:0.0001|max:99999999|decimal:0,4',
            'handling.*.weight_up_to_price' => 'nullable|numeric|min:0|max:999999999.99',
            'handling.*.weight_over_price' => 'nullable|numeric|min:0|max:999999999.99',
            'handling.*.id' => 'required|integer|distinct|exists:delivery_handling_types,id',
            'handling.*.base_price' => 'nullable|numeric|min:0|max:999999999.99',
            'handling.*.elevator_price' => 'nullable|numeric|min:0|max:999999999.99',
            'handling.*.floor_prices' => 'sometimes|array|max:300',
            'handling.*.floor_prices.*' => 'array:floor,price',
            'handling.*.floor_prices.*.floor' => 'required|integer|min:0|max:300',
            'handling.*.floor_prices.*.price' => 'required|numeric|min:0|max:999999999.99',
            'additional' => 'sometimes|array|max:100',
            'additional.*' => 'array:id,price',
            'additional.*.id' => 'required|integer|distinct|exists:additional_services,id',
            'additional.*.price' => 'required|numeric|min:0|max:999999999.99',
        ])->after(function ($validator) use ($tariffs): void {
            if (! empty($tariffs['requires_assembly']) && ! isset($tariffs['assembly_price'])) {
                $validator->errors()->add('assembly_price', 'Укажите стоимость обязательной сборки.');
            }
            foreach ($tariffs['handling'] ?? [] as $index => $handling) {
                if (! is_array($handling) || ! is_array($handling['floor_prices'] ?? [])) {
                    continue;
                }
                $floors = array_map('intval', array_column($handling['floor_prices'] ?? [], 'floor'));
                if (count(array_unique($floors)) !== count($floors)) {
                    $validator->errors()->add("handling.$index.floor_prices", 'Этажи не должны повторяться.');
                }
                $manual = isset($handling['first_floor_price']) || isset($handling['next_floor_price']);
                $weighted = isset($handling['weight_limit_kg']) || isset($handling['weight_up_to_price']) || isset($handling['weight_over_price']);
                if (! $manual && ! $weighted) {
                    continue;
                }
                $type = is_numeric($handling['id'] ?? null) ? DeliveryHandlingType::find($handling['id']) : null;
                if ($manual && (! $type?->requires_floor || $type->requires_elevator || ! isset($handling['first_floor_price'], $handling['next_floor_price']))) {
                    $validator->errors()->add("handling.$index.first_floor_price", 'Для ручного подъёма укажите стоимость первого и каждого следующего этажа.');
                }
                if ($weighted && (! $type?->requires_elevator || ! isset($handling['weight_limit_kg'], $handling['weight_up_to_price'], $handling['weight_over_price']))) {
                    $validator->errors()->add("handling.$index.weight_limit_kg", 'Для подъёма на лифте укажите порог веса и обе стоимости.');
                }
                if (($manual && $weighted) || isset($handling['base_price']) || isset($handling['elevator_price']) || $floors !== []) {
                    $validator->errors()->add("handling.$index.id", 'Используйте либо новую формулу, либо фиксированный тариф и таблицу этажей.');
                }
            }
        })->validate();
    }

    /** Weight is stored in kg with four decimal places. Sum actual physical units without floating-point threshold errors. */
    public function shipmentWeight(iterable $products, array $quantities): ?int
    {
        $byId = collect($products)->keyBy('id');
        $total = 0;
        foreach ($quantities as $id => $quantity) {
            $weight = $byId->get($id)?->weight;
            if (! is_numeric($weight) || ! is_finite((float) $weight) || $weight <= 0 || $quantity < 1) {
                return null;
            }
            $units = (int) round((float) $weight * 10000);
            if ($units <= 0 || $quantity > intdiv(PHP_INT_MAX - $total, $units)) {
                return null;
            }
            $total += $units * $quantity;
        }
        return $total > 0 ? $total : null;
    }

    /** Recheck a weighted quote against current locked SKU rows before any stock change. */
    public function assertShipmentWeight(array $quote, iterable $products): void
    {
        if (! isset($quote['_handling_weight_units'])) {
            return;
        }
        $quantities = array_column($quote['items'], 'quantity', 'product_id');
        if ($this->shipmentWeight($products, $quantities) !== $quote['_handling_weight_units']) {
            throw ValidationException::withMessages(['delivery' => 'Условия доставки изменились. Пересчитайте заказ.']);
        }
    }

    private function weightPrice(array $rate, int $weightUnits): float
    {
        return (float) ($weightUnits <= (int) round((float) $rate['weight_limit_kg'] * 10000)
            ? $rate['weight_up_to_price'] : $rate['weight_over_price']);
    }

    private function optionRate(array $rate, ?int $weightUnits): array
    {
        if (isset($rate['weight_limit_kg']) && $weightUnits !== null) {
            // Public options report only the price for this actual shipment, not an arbitrary threshold guess.
            $rate['base_price'] = $rate['elevator_price'] = $this->weightPrice($rate, $weightUnits);
            unset($rate['weight_limit_kg'], $rate['weight_up_to_price'], $rate['weight_over_price']);
        }
        return $rate;
    }

    public function calculate(WarehouseDeliveryProfile $profile, array $selection, ?int $weightUnits = null): array
    {
        if ($profile->service_tariffs === null) {
            throw ValidationException::withMessages(['services' => 'Сохраните тарифы услуг в профиле склада. Старый расчёт по локации отключён.']);
        }
        $tariffs = $this->validateTariffs($profile->service_tariffs);
        $assembly = ! empty($selection['requires_assembly']) || ! empty($tariffs['requires_assembly']);
        $result = ['handling_cost' => 0.0, 'assembly_cost' => 0.0, 'additional_services_cost' => 0.0,
            'additional_services' => [], 'assembly_days' => null, 'requires_assembly' => $assembly];
        if (! empty($selection['delivery_handling_type_id'])) {
            $type = DeliveryHandlingType::where('is_active', true)->find($selection['delivery_handling_type_id']);
            $rate = collect($tariffs['handling'] ?? [])->firstWhere('id', $selection['delivery_handling_type_id']);
            $floor = $selection['delivery_floor'] ?? null;
            if (! $type || ! $rate || ($type->requires_floor && $floor === null)
                || ($floor !== null && (filter_var($floor, FILTER_VALIDATE_INT) === false || $floor < 0))
                || ($type->max_floor !== null && $floor !== null && $floor > $type->max_floor)) {
                throw ValidationException::withMessages(['delivery_handling_type_id' => 'Подъём недоступен: проверьте тариф и этаж.']);
            }
            if (isset($rate['first_floor_price'])) {
                if ($floor === null || $floor < 1 || $floor > 300) {
                    throw ValidationException::withMessages(['delivery_floor' => 'Укажите этаж от 1 до 300.']);
                }
                $price = $rate['first_floor_price'] + ($floor - 1) * $rate['next_floor_price'];
            } elseif (isset($rate['weight_limit_kg'])) {
                if ($weightUnits === null) {
                    throw ValidationException::withMessages(['delivery_handling_type_id' => 'Подъём на лифте недоступен: не указан вес одного или нескольких товаров.']);
                }
                $price = $this->weightPrice($rate, $weightUnits);
                $result['_handling_weight_units'] = $weightUnits;
            } else {
                $price = $type->code === 'elevator' && isset($rate['elevator_price']) ? $rate['elevator_price']
                    : (($floor !== null ? collect($rate['floor_prices'] ?? [])->firstWhere('floor', $floor)['price'] ?? null : null) ?? $rate['base_price'] ?? null);
            }
            if ($price === null) {
                throw ValidationException::withMessages(['delivery_handling_type_id' => 'Стоимость подъёма не настроена в профиле склада.']);
            }
            $result['handling_cost'] = round((float) $price, 2);
        }
        if ($assembly) {
            if (! isset($tariffs['assembly_price'])) {
                throw ValidationException::withMessages(['requires_assembly' => 'Стоимость сборки не настроена в профиле склада.']);
            }
            $result['assembly_cost'] = round((float) $tariffs['assembly_price'], 2);
            $result['assembly_days'] = isset($tariffs['assembly_days']) ? (int) $tariffs['assembly_days'] : null;
        }
        $seen = [];
        foreach ($selection['additional_services'] ?? [] as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (isset($seen[$id]) || array_key_exists('price', $item)) {
                throw ValidationException::withMessages(['additional_services' => 'Услуги не должны повторяться; цену рассчитывает сервер.']);
            }
            $seen[$id] = true;
            $service = AdditionalService::where('is_active', true)->find($id);
            $rate = collect($tariffs['additional'] ?? [])->firstWhere('id', $id);
            if (! $service || $service->price_type !== 'fixed' || ! $rate) {
                throw ValidationException::withMessages(['additional_services' => 'Для услуги нет фиксированного тарифа в профиле склада.']);
            }
            $price = round((float) $rate['price'], 2);
            $result['additional_services'][] = ['id' => $id, 'name' => $service->name, 'price' => $price, 'price_type' => 'fixed', 'icon' => $service->icon];
            $result['additional_services_cost'] = round($result['additional_services_cost'] + $price, 2);
        }

        return $result;
    }
}
