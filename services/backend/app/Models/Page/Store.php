<?php

namespace App\Models\Page;

use App\Contracts\Models\PageableContract;
use App\Models\Shipping\ShippingLocation;
use App\Models\Traits\Cacheable;
use App\Models\Traits\Pageable;
use App\Models\Traits\SEO\MetaUniversalSEO;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RalphJSmit\Laravel\SEO\Support\HasSEO;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Store extends Model implements HasMedia, PageableContract
{
    use Cacheable, HasFactory, HasSEO, InteractsWithMedia, MetaUniversalSEO, Pageable;

    public const ROOT_PATH = '/stores';

    public const ACTIVE = true;

    public function flushCache(): void
    {
        // File/database/array caches have no tags; version all city-filtered API keys.
        \Illuminate\Support\Facades\Cache::forever('store_api_revision', (string) \Illuminate\Support\Str::uuid());
        $this->performCacheFlush();
    }

    protected $fillable = [
        'name',
        'slug',
        'address',
        'city',
        'phone',
        'email',
        'hours',
        'coordinates',
        'latitude',
        'longitude',
        'yandex_map',
        'description',
        'is_active',
        'priority',
        'shipping_location_id',
        'physical_site_id',
        'warehouse_id',
        'pickup_enabled',
        'opening_hours',
        'opening_exceptions',
        'timezone',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'priority' => 'integer',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'pickup_enabled' => 'boolean',
        'opening_hours' => 'array',
        'opening_exceptions' => 'array',
    ];

    /**
     * Boot the model.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::bootCacheable();

        // Автоматически парсим coordinates в latitude и longitude
        static::saving(function ($store) {
            if ($store->isDirty('opening_hours') || $store->isDirty('timezone') || $store->isDirty('opening_exceptions')) {
                if ($store->opening_exceptions && blank($store->timezone)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['timezone' => 'Укажите часовой пояс исключений графика.']);
                }
                app(\App\Services\Shipping\StoreOpeningHours::class)->validate($store->opening_hours, $store->timezone ?? 'Europe/Moscow', $store->opening_exceptions);
            }
            if ($store->coordinates && ! $store->latitude && ! $store->longitude) {
                $coords = explode(',', trim($store->coordinates));
                if (count($coords) === 2) {
                    $store->latitude = trim($coords[0]);
                    $store->longitude = trim($coords[1]);
                }
            }
        });
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory()
    {
        return \Database\Factories\StoreFactory::new();
    }

    /**
     * Get root path constant.
     */
    public static function getRootPath(): string
    {
        return self::ROOT_PATH;
    }

    /**
     * Get active status constant.
     */
    public static function getActiveConstant(): bool
    {
        return self::ACTIVE;
    }

    /**
     * Get the name of the active field.
     */
    public static function getActiveFieldName(): string
    {
        return 'is_active';
    }

    /**
     * Get the name of the sort field.
     */
    public static function getSortFieldName(): string
    {
        return 'priority';
    }

    /**
     * Get full URL path for the store.
     */
    public function getFullPathAttribute(): ?string
    {
        if (! $this->slug) {
            return null;
        }

        return self::ROOT_PATH.'/'.$this->slug;
    }

    /**
     * Получить регион магазина.
     */
    public function region(): BelongsTo
    {
        return $this->belongsTo(ShippingLocation::class, 'shipping_location_id');
    }

    public function physicalSite(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Inventory\PhysicalSite::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Inventory\Warehouse::class);
    }

    /**
     * Scope a query to filter by city.
     */
    public function scopeByCity(Builder $query, string $city): Builder
    {
        return $query->where('city', $city);
    }

    /**
     * Get coordinates as array.
     */
    public function getCoordinatesArrayAttribute(): ?array
    {
        if ($this->latitude && $this->longitude) {
            return [
                'lat' => (float) $this->latitude,
                'lng' => (float) $this->longitude,
            ];
        }

        if ($this->coordinates) {
            $coords = explode(',', trim($this->coordinates));
            if (count($coords) === 2) {
                return [
                    'lat' => (float) trim($coords[0]),
                    'lng' => (float) trim($coords[1]),
                ];
            }
        }

        return null;
    }

    /**
     * Register media collections.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('image')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->singleFile();
    }

    /**
     * Register media conversions.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        // Конверсия для миниатюр (thumb)
        $this->addMediaConversion('thumb')
            ->width(300)
            ->height(300)
            ->fit(Fit::Crop, 300, 300)
            ->optimize()
            ->performOnCollections('image');

        // Конверсия для основного изображения (Full HD)
        $this->addMediaConversion('fullhd')
            ->width(1920)
            ->height(1080)
            ->fit(Fit::Contain, 1920, 1080)
            ->optimize()
            ->performOnCollections('image');

        // Конверсия для среднего размера (HD)
        $this->addMediaConversion('hd')
            ->width(1280)
            ->height(720)
            ->fit(Fit::Contain, 1280, 720)
            ->optimize()
            ->performOnCollections('image');
    }
}
