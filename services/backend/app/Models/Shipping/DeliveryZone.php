<?php

namespace App\Models\Shipping;

use App\Models\Traits\InvalidatesFulfillment;
use App\Services\Shipping\DirectoryCoverage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;

class DeliveryZone extends Model
{
    use InvalidatesFulfillment;

    protected $fillable = ['name', 'directory_territories', 'warehouse_priorities', 'priority', 'is_active', 'blocks_delivery'];

    protected $attributes = ['warehouse_priorities' => '[]', 'priority' => 100, 'is_active' => false];

    protected $casts = [
        'directory_territories' => 'array',
        'warehouse_priorities' => 'array',
        'priority' => 'integer',
        'is_active' => 'boolean',
        'blocks_delivery' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $zone): void {
            Validator::make($zone->getAttributes() + ['territories' => $zone->directory_territories, 'sources' => $zone->warehouse_priorities], [
                'name' => 'required|string|max:255',
                'priority' => 'required|integer|min:0',
                'territories' => 'required|array|min:1',
                'sources' => 'present|array',
                'sources.*.warehouse_id' => 'required|integer|distinct|exists:warehouses,id',
            ])->validate();

            if ($zone->isDirty('directory_territories')) {
                $zone->directory_territories = app(DirectoryCoverage::class)->verify($zone->directory_territories);
            }
            $zone->warehouse_priorities = array_values($zone->warehouse_priorities ?? []);
        });
    }

    public function deliveryProfiles(): HasMany
    {
        return $this->hasMany(WarehouseDeliveryProfile::class);
    }
}
