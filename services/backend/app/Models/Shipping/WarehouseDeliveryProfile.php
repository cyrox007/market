<?php

namespace App\Models\Shipping;

use App\Models\Inventory\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class WarehouseDeliveryProfile extends Model
{
    use \App\Models\Traits\InvalidatesFulfillment;
    protected $attributes = ['service_tariffs' => '[]'];

    protected $fillable = [
        'warehouse_id', 'delivery_zone_id', 'delivery_service_profile_id', 'name', 'coverage_type', 'radius_km', 'base_price', 'price_per_km',
        'free_delivery_threshold', 'delivery_days_min', 'delivery_days_max', 'priority',
        'is_active', 'constraints', 'directory_territories', 'service_tariffs', 'territory_overrides',
    ];

    protected function casts(): array
    {
        return [
            'radius_km' => 'decimal:2',
            'base_price' => 'decimal:2',
            'price_per_km' => 'decimal:4',
            'free_delivery_threshold' => 'decimal:2',
            'delivery_days_min' => 'integer',
            'delivery_days_max' => 'integer',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'constraints' => 'array',
            'directory_territories' => 'array',
            'service_tariffs' => 'array',
            'territory_overrides' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $profile): void {
            if ($profile->isDirty('service_tariffs') && $profile->service_tariffs !== null) {
                $profile->service_tariffs = app(\App\Services\Shipping\WarehouseServices::class)->validateTariffs($profile->service_tariffs ?? []);
            }
            if ($profile->delivery_zone_id !== null && $profile->coverage_type === 'radius') {
                throw \Illuminate\Validation\ValidationException::withMessages(['delivery_zone_id' => 'Общая зона применяется только к территориям или гибридному покрытию.']);
            }
            if ($profile->isDirty('directory_territories') && $profile->directory_territories) {
                $profile->directory_territories = app(\App\Services\Shipping\DirectoryCoverage::class)->verify($profile->directory_territories);
            }
            if ($profile->isDirty('territory_overrides') || ($profile->territory_overrides && $profile->isDirty(['delivery_zone_id', 'directory_territories', 'coverage_type', 'base_price', 'delivery_days_min', 'delivery_days_max']))) {
                $profile->territory_overrides = app(\App\Services\Shipping\WarehouseCoverage::class)->validateOverrides($profile);
            }
            if ((float) $profile->base_price < 0 || (float) $profile->price_per_km < 0
                || $profile->delivery_days_min < 0 || $profile->delivery_days_max < $profile->delivery_days_min
                || ! in_array($profile->coverage_type ?? 'locations', ['locations', 'radius', 'hybrid'], true)
                || (in_array($profile->coverage_type, ['radius', 'hybrid'], true) && (float) $profile->radius_km <= 0)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['coverage_type' => 'Проверьте радиус, стоимость и диапазон сроков доставки.']);
            }
        });
    }

    public function serviceProfile(): BelongsTo
    {
        return $this->belongsTo(DeliveryServiceProfile::class, 'delivery_service_profile_id');
    }

    /** Индивидуальные тарифы не подменяют отключённый общий профиль. */
    public function effectiveServiceTariffs(): ?array
    {
        if ($this->delivery_service_profile_id === null) {
            return $this->service_tariffs;
        }

        return $this->serviceProfile?->is_active ? $this->serviceProfile->service_tariffs : null;
    }

    public function deliveryZone(): BelongsTo
    {
        return $this->belongsTo(DeliveryZone::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
