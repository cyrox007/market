<?php

namespace App\Models\Shipping;

use App\Models\Traits\InvalidatesFulfillment;
use App\Services\Shipping\WarehouseServices;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryServiceProfile extends Model
{
    use InvalidatesFulfillment;

    protected $fillable = ['name', 'service_tariffs', 'is_active'];

    protected $attributes = ['service_tariffs' => '[]', 'is_active' => false];

    protected $casts = ['service_tariffs' => 'array', 'is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $profile): void {
            $profile->service_tariffs = app(WarehouseServices::class)->validateTariffs($profile->service_tariffs ?? []);
        });
    }

    public function deliveryProfiles(): HasMany
    {
        return $this->hasMany(WarehouseDeliveryProfile::class);
    }
}
