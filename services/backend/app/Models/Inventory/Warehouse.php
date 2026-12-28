<?php

namespace App\Models\Inventory;

use App\Models\Product\Manufacturer;
use App\Models\Shipping\ShippingLocation;
use App\Models\Shipping\WarehouseDeliveryProfile;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Warehouse extends Model
{
    use HasFactory;
    use \App\Models\Traits\InvalidatesFulfillment;

    protected $fillable = [
        'external_id',
        'name',
        'source_type',
        'manufacturer_id',
        'stock_mode',
        'address',
        'address_external_id',
        'physical_site_id',
        'gar_guid',
        'kladr_code',
        'address_snapshot',
        'coordinate_source',
        'coordinate_precision',
        'latitude',
        'longitude',
        'processing_days_min',
        'processing_days_max',
        'is_active',
        'pickup_enabled',
        'pickup_opening_hours',
        'pickup_opening_exceptions',
        'pickup_timezone',
        'meta',
    ];

    protected $casts = [
        'is_active' => 'bool',
        'pickup_enabled' => 'boolean',
        'pickup_opening_hours' => 'array',
        'pickup_opening_exceptions' => 'array',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'processing_days_min' => 'integer',
        'processing_days_max' => 'integer',
        'meta' => 'array',
        'address_snapshot' => 'array',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $warehouse): void {
            if ($warehouse->addressPending() && ($warehouse->source_type !== 'physical' || $warehouse->stock_mode !== 'quantity'
                || $warehouse->pickup_enabled || $warehouse->physical_site_id || filled($warehouse->address)
                || filled($warehouse->address_external_id) || filled($warehouse->gar_guid) || filled($warehouse->kladr_code)
                || filled($warehouse->address_snapshot) || filled($warehouse->latitude) || filled($warehouse->longitude)
                || ($warehouse->exists && $warehouse->deliveryProfiles()->exists()))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['address_pending' => 'Склад без адреса предназначен только для учёта остатков. Сначала сохраните проверенный адрес.']);
            }
            if ($warehouse->isDirty('pickup_opening_hours') || $warehouse->isDirty('pickup_timezone') || $warehouse->isDirty('pickup_opening_exceptions')) {
                if (($warehouse->pickup_opening_hours || $warehouse->pickup_opening_exceptions) && blank($warehouse->pickup_timezone)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['pickup_timezone' => 'Укажите часовой пояс графика самовывоза.']);
                }
                try {
                    app(\App\Services\Shipping\StoreOpeningHours::class)->validate(
                        $warehouse->pickup_opening_hours, $warehouse->pickup_timezone ?? 'Europe/Moscow', $warehouse->pickup_opening_exceptions);
                } catch (\Illuminate\Validation\ValidationException $error) {
                    $messages = [];
                    foreach ($error->errors() as $key => $errors) {
                        $messages[preg_replace('/^(opening_hours|opening_exceptions|timezone)(?=\.|$)/', 'pickup_$1', $key)] = $errors;
                    }
                    throw \Illuminate\Validation\ValidationException::withMessages($messages);
                }
            }
        });
        static::creating(function (self $warehouse): void {
            $warehouse->external_id ??= (string) Str::uuid();
        });
    }

    public function addressPending(): bool
    {
        return ($this->meta['address_pending'] ?? false) === true;
    }

    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(Manufacturer::class);
    }

    public function physicalSite(): BelongsTo
    {
        return $this->belongsTo(PhysicalSite::class);
    }

    public function stores(): HasMany
    {
        return $this->hasMany(\App\Models\Page\Store::class);
    }

    public function dispatchCoordinates(): ?array
    {
        // A warehouse's explicit loading gate takes precedence over the site's point.
        if ($this->latitude !== null && $this->longitude !== null) {
            return ['latitude' => (float) $this->latitude, 'longitude' => (float) $this->longitude];
        }
        $site = $this->physicalSite;

        return $site?->latitude !== null && $site?->longitude !== null
            ? ['latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude] : null;
    }

    public function shippingLocations(): BelongsToMany
    {
        return $this->belongsToMany(
            ShippingLocation::class,
            'warehouse_shipping_location',
            'warehouse_id',
            'shipping_location_id'
        )->withTimestamps();
    }

    public function productStocks(): HasMany
    {
        return $this->hasMany(ProductWarehouseStock::class);
    }

    public function deliveryProfiles(): HasMany
    {
        return $this->hasMany(WarehouseDeliveryProfile::class);
    }

    public function productAvailabilities(): HasMany
    {
        return $this->hasMany(SourceProductAvailability::class);
    }
}
