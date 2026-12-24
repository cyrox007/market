<?php

namespace App\Models\Product;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Attribute extends Model
{
    use HasFactory;

    /** Slug атрибута «Производитель» (импорт из 1С, фильтры, карточка товара) */
    public const SLUG_MANUFACTURER = 'proizvoditel';

    /** Slug коммерческого атрибута «Размер». Не связан с физическими length/width/height. */
    public const SLUG_SIZE = 'size';

    /** Старая характеристика «Цвет»: заменена цветовыми решениями, записи остаются в базе до очистки данных. */
    public const SLUG_LEGACY_COLOR = 'color';

    public const SCOPE_WITHOUT_LEGACY_COLOR = 'without_legacy_color';

    /** Slug атрибута «Вариант» — используется в вариациях, значение вручную или из импорта (опции) */
    public const SLUG_VARIANT = 'variant';

    /**
     * Нормализовать имена системных характеристик из внешних источников.
     * Узкие точные соответствия не затрагивают «Размер упаковки», «Цвет каркаса» и т.п.
     */
    public static function canonicalSlugForName(string $name): string
    {
        return match (mb_strtolower(trim($name))) {
            'размер', 'size' => self::SLUG_SIZE,
            default => Str::slug($name),
        };
    }

    protected $table = 'product_attributes';

    /**
     * Системный атрибут «Вариант» — хранит название торгового предложения (значение из модалки / импорта).
     * Создаётся автоматически, если в справочнике ещё нет записи.
     */
    public static function ensureVariantAttribute(): self
    {
        $attribute = static::firstOrCreate(
            ['slug' => self::SLUG_VARIANT],
            [
                'name' => 'Вариант',
                'type' => 'string',
                'is_filterable' => false,
                'is_use_in_variations' => true,
                'allow_custom_value' => true,
                'sort_order' => 4,
            ],
        );

        if (! $attribute->is_use_in_variations || ! $attribute->allow_custom_value) {
            $attribute->forceFill([
                'is_use_in_variations' => true,
                'allow_custom_value' => true,
            ])->saveQuietly();
        }

        return $attribute;
    }

    /**
     * Boot the model.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::addGlobalScope(self::SCOPE_WITHOUT_LEGACY_COLOR, fn ($query) => $query->where('product_attributes.slug', '!=', self::SLUG_LEGACY_COLOR));

        // Сбрасываем кэш товаров при изменении атрибута
        static::saved(function ($attribute) {
            \App\Models\Product\Product::flushAllProductCaches();
        });

        static::deleted(function ($attribute) {
            \App\Models\Product\Product::flushAllProductCaches();
        });
    }

    /** @return int[] id характеристик, скрытых от форм, фильтров и API */
    public static function hiddenIds(): array
    {
        return static::withoutGlobalScope(self::SCOPE_WITHOUT_LEGACY_COLOR)
            ->where('slug', self::SLUG_LEGACY_COLOR)->pluck('id')->all();
    }

    protected $fillable = [
        'name',
        'slug',
        'type',
        'is_filterable',
        'filter_by_search',
        'is_required',
        'is_use_in_variations',
        'allow_custom_value',
        'sort_order',
        'is_multiple'
    ];

    protected $casts = [
        'is_multiple' => 'boolean',
        'is_filterable' => 'boolean',
        'filter_by_search' => 'boolean',
        'is_required' => 'boolean',
        'is_use_in_variations' => 'boolean',
        'allow_custom_value' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Scope: атрибуты, участвующие в торговых предложениях (вариациях)
     */
    public function scopeVariationAttributes($query)
    {
        return $query->where('is_use_in_variations', true)->orderBy('sort_order');
    }

    /**
     * Scope: характеристики, которые задаются в секции «Характеристики товара».
     * Производитель — своим полем. Общие значения доступны и у вариативного товара;
     * собственное значение предложения имеет приоритет при наследовании.
     */
    public function scopeAssignableToProduct($query, ?Product $product)
    {
        return $query
            ->where('slug', '!=', self::SLUG_MANUFACTURER);
    }

    /**
     * Получить все значения характеристики
     */
    public function values(): HasMany
    {
        return $this->hasMany(AttributeValue::class, 'attribute_id');
    }

    /**
     * Получить продукты с этой характеристикой
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            Product::class,
            'product_product_attributes',
            'attribute_id',
            'product_id'
        )->withPivot('attribute_value_id')->withTimestamps();
    }

    /**
     * Получить категории, для которых этот атрибут является атрибутом вариаций по умолчанию
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            Category::class,
            'category_variation_attributes',
            'attribute_id',
            'category_id'
        )->withTimestamps();
    }

    /**
     * Получить значения, отсортированные по sort_order
     */
    public function orderedValues(): HasMany
    {
        return $this->values()->orderBy('sort_order');
    }

}
