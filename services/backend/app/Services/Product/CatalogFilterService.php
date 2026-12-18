<?php

namespace App\Services\Product;

use App\Models\Product\Attribute;
use App\Models\Product\Product;
use App\Models\Product\RoomFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Catalog predicates operate on one sellable SKU, never independent sibling variants. */
class CatalogFilterService
{
    public const DIMENSIONS = ['width' => 'sirina-mm', 'depth' => 'glubina-mm', 'height' => 'vysota-mm'];

    public function __construct(private readonly ColorCatalogFilter $colors = new ColorCatalogFilter)
    {
    }

    private array $attributesBySlug = [];

    private array $matches = [];
    private array $facetSkuIds = [];
    private bool $applyPricingRules = true;

    public function withoutPricingRules(): static
    {
        $this->applyPricingRules = false;
        return $this;
    }

    private ?\App\Models\Shipping\ShippingLocation $location = null;

    public function forLocation(?\App\Models\Shipping\ShippingLocation $location): self
    {
        $this->facetSkuIds = [];
        $this->location = $location;
        return $this;
    }

    private function attribute(string $slug): ?Attribute
    {
        if (! array_key_exists($slug, $this->attributesBySlug)) {
            $this->attributesBySlug[$slug] = Attribute::where('slug', $slug)->first();
        }

        return $this->attributesBySlug[$slug];
    }

    public function filters(array $input, array $mandatory = [], ?string $except = null): array
    {
        $attrs = $input['attributes'] ?? [];
        $values = $this->tokens($input['sizes'] ?? []);
        $attrs[Attribute::SLUG_SIZE] = array_values(array_unique(array_merge($this->tokens($attrs[Attribute::SLUG_SIZE] ?? []), $values)));
        $colorFilters = $this->colors->filters(
            $this->tokens($input['colors'] ?? []),
            array_map(fn ($values) => $this->tokens($values), (array) ($input['element_colors'] ?? [])),
            array_key_exists('colors', $mandatory) ? $this->tokens($mandatory['colors']) : null,
            $except,
        );
        unset($mandatory['colors']);
        $input['attribute_search'] = $this->searchTerms($input['attribute_search'] ?? []);
        if ($except !== null) {
            unset($attrs[$except], $input['attribute_search'][$except], $input[$except.'_min'], $input[$except.'_max']);
            if (isset(self::DIMENSIONS[$except])) {
                unset($attrs[self::DIMENSIONS[$except]]);
            }
            if ($except === 'on_sale') {
                $input['on_sale'] = false;
            }
        }
        $narrowed = RoomFilters::narrow($mandatory, [
            'price_min' => $input['price_min'] ?? null,
            'price_max' => $input['price_max'] ?? null,
            'attributes' => array_filter($attrs),
        ]);
        $attrs = $narrowed['attributes'] ?? [];

        return array_replace($input, $narrowed, ['attributes' => $attrs], $colorFilters);
    }

    public function apply(Builder $roots, array $filters): Builder
    {
        if (! $this->hasPredicates($filters)) {
            return $roots;
        }

        return $roots->whereIn('products.id', $this->skus(clone $roots, $filters)->select('products.id'));
    }

    private function hasPredicates(array $filters): bool
    {
        if (! empty($filters['attributes']) || ! empty($filters['attribute_search']) || ! empty($filters['on_sale'])
            || $this->colors->hasPredicates($filters)) {
            return true;
        }
        foreach (array_merge(['price'], array_keys(self::DIMENSIONS)) as $key) {
            foreach (['min', 'max'] as $bound) {
                if (isset($filters[$key.'_'.$bound]) && $filters[$key.'_'.$bound] !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    public function skus(Builder $roots, array $filters): Builder
    {
        $ids = (clone $roots)->reorder()->select('products.id')->setEagerLoads([]);
        $sku = Product::query()->catalogItems()->whereIn('products.id', $ids);
        $sku->joinSub(app(CatalogPrice::class)->rows($this->location, $this->applyPricingRules), 'catalog_prices', 'catalog_prices.sku_id', '=', 'products.id');
        foreach (['min' => '>=', 'max' => '<='] as $bound => $operator) {
            if (isset($filters['price_'.$bound]) && $filters['price_'.$bound] !== '') {
                $sku->whereRaw('CAST(catalog_prices.effective_price AS DECIMAL(20,4)) '.$operator.' CAST(? AS DECIMAL(20,4))', [(float) $filters['price_'.$bound]]);
            }
        }
        if (! empty($filters['on_sale'])) {
            $sku->whereColumn($this->applyPricingRules ? 'catalog_prices.reference_price' : 'products.original_price', '>', 'catalog_prices.effective_price');
        }
        foreach ($filters['attributes'] ?? [] as $slug => $values) {
            $values = $this->tokens($values);
            if ($values === []) {
                $sku->whereRaw('1 = 0'); // Empty mandatory-room intersection must fail closed.

                continue;
            }
            $attribute = $this->attribute($slug);
            if (! $attribute) {
                $sku->whereRaw('1 = 0');

                continue;
            }
            [$resolved, $custom] = $this->resolveMatches($attribute, $values);
            $sku->whereExists(function ($sub) use ($attribute, $resolved, $custom) {
                $sub->selectRaw('1')->fromSub($this->effectiveRows($attribute), 'av')
                    ->whereColumn('av.sku_id', 'products.id')
                    ->where(function ($v) use ($resolved, $custom) {
                        $v->whereIn('av.attribute_value_id', $resolved)->orWhereIn('av.custom_value', $custom);
                    });
            });
        }
        foreach ($filters['attribute_search'] ?? [] as $slug => $term) {
            $attribute = $this->attribute($slug);
            if (! $attribute) {
                $sku->whereRaw('1 = 0');

                continue;
            }
            $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
            $sku->whereExists(function ($sub) use ($attribute, $pattern) {
                $sub->selectRaw('1')->fromSub($this->effectiveRows($attribute), 'av')
                    ->leftJoin('product_attribute_values as searched_value', 'searched_value.id', '=', 'av.attribute_value_id')
                    ->whereColumn('av.sku_id', 'products.id')
                    ->whereRaw('COALESCE(searched_value.value, av.custom_value) LIKE ?', [$pattern]);
            });
        }
        $this->colors->apply($sku, $filters);
        foreach (self::DIMENSIONS as $key => $slug) {
            $min = $filters[$key.'_min'] ?? null;
            $max = $filters[$key.'_max'] ?? null;
            if ($min === null && $max === null) {
                continue;
            }
            $attribute = $this->attribute($slug);
            if (! $attribute) {
                $sku->whereRaw('1 = 0');

                continue;
            }
            $sku->whereExists(function ($sub) use ($attribute, $min, $max) {
                $sub->selectRaw('1')->fromSub($this->numericRows($attribute), 'dimension')
                    ->whereColumn('dimension.sku_id', 'products.id');
                if ($min !== null) {
                    $sub->where('dimension.mm', '>=', $min);
                }
                if ($max !== null) {
                    $sub->where('dimension.mm', '<=', $max);
                }
            });
        }

        return $sku;
    }

    private function resolveMatches(Attribute $attribute, array $values): array
    {
        sort($values);
        $key = $attribute->id.':'.json_encode($values);
        if (! isset($this->matches[$key])) {
            $tokens = collect($values)->flatMap(fn ($v) => [mb_strtolower($v), Str::slug($v)])->unique()->all();
            $resolved = $attribute->values()->get()->filter(fn ($v) => in_array(mb_strtolower($v->slug ?? ''), $tokens, true)
                || in_array(mb_strtolower($v->value), $tokens, true) || in_array(Str::slug($v->value), $tokens, true))->pluck('id')->all();
            // Resolve exact custom values once; do not use substring matches (red must not match redwood).
            $rows = $this->rows($attribute)->whereNotNull('custom_value')->distinct()->pluck('custom_value');
            $custom = $rows->filter(fn ($v) => in_array(mb_strtolower(trim($v)), $tokens, true)
                || in_array(Str::slug($v), $tokens, true))->all();
            $this->matches[$key] = [$resolved, $custom];
        }

        return $this->matches[$key];
    }

    private function tokens(mixed $values): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v),
            is_array($values) ? $values : explode(',', (string) $values)), fn ($v) => $v !== '')));
    }

    /** @return array<string, string> строка поиска по ЧПУ характеристики */
    private function searchTerms(mixed $input): array
    {
        $terms = [];
        foreach (is_array($input) ? $input : [] as $slug => $term) {
            $term = is_string($term) ? trim($term) : '';
            if ($term !== '') {
                $terms[(string) $slug] = mb_substr($term, 0, 100);
            }
        }

        return $terms;
    }

    /** One storage pivot; a SKU's own attribute overrides an inherited root attribute. */
    private function rows(Attribute $attribute): \Illuminate\Database\Query\Builder
    {
        return DB::query()->fromSub(DB::table('product_product_attributes')->where('attribute_id', $attribute->id)
            ->select('product_id', 'attribute_value_id', 'custom_value'), 'stored');
    }

    /** @param Attribute|Attribute[] $attributes */
    private function effectiveRows(Attribute|array $attributes, array|Builder|null $skus = null): \Illuminate\Database\Query\Builder
    {
        $attributes = is_array($attributes) ? $attributes : [$attributes];
        $within = fn ($query, string $column) => $skus === null ? $query : $query->whereIn($column, is_array($skus) ? $skus : clone $skus);
        $direct = $within(DB::table('product_product_attributes as own')
            ->whereIn('own.attribute_id', array_map(fn (Attribute $attribute) => $attribute->id, $attributes)), 'own.product_id')
            ->selectRaw('own.attribute_id, own.product_id as sku_id, own.attribute_value_id, own.custom_value');
        // Variation attributes are SKU-specific; parent's option list must not grant every SKU all colors.
        $inheritable = array_values(array_map(fn (Attribute $attribute) => $attribute->id, array_filter($attributes,
            fn (Attribute $attribute) => ! $attribute->is_use_in_variations && $attribute->slug !== Attribute::SLUG_SIZE)));
        if ($inheritable === []) {
            return $direct;
        }
        $inherited = $within(DB::table('products as inheriting_sku')
            ->join('product_product_attributes as root_value', 'root_value.product_id', '=', 'inheriting_sku.parent_product_id')
            ->whereIn('root_value.attribute_id', $inheritable), 'inheriting_sku.id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('product_product_attributes as sku_value')
                ->whereColumn('sku_value.product_id', 'inheriting_sku.id')
                ->whereColumn('sku_value.attribute_id', 'root_value.attribute_id'))
            ->selectRaw('root_value.attribute_id, inheriting_sku.id as sku_id, root_value.attribute_value_id, root_value.custom_value');

        return $direct->unionAll($inherited);
    }

    private function numericRows(Attribute $attribute): \Illuminate\Database\Query\Builder
    {
        $raw = DB::query()->fromSub($this->effectiveRows($attribute), 'effective')
            ->leftJoin('product_attribute_values as numeric_value', 'numeric_value.id', '=', 'effective.attribute_value_id')
            ->selectRaw("effective.sku_id, REPLACE(TRIM(COALESCE(numeric_value.value, effective.custom_value)), ',', '.') as raw_mm");
        $valid = DB::query()->fromSub($raw, 'raw_dimension');
        if (DB::connection()->getDriverName() === 'sqlite') {
            $valid->whereRaw("raw_mm != '' AND raw_mm NOT LIKE '.%' AND raw_mm NOT LIKE '%.' AND raw_mm NOT GLOB '*[^0-9.]*' AND raw_mm GLOB '*[0-9]*' AND LENGTH(raw_mm) - LENGTH(REPLACE(raw_mm, '.', '')) <= 1");
        } else {
            $valid->whereRaw("raw_mm REGEXP '^[0-9]+([.][0-9]+)?$'");
        }

        return $valid->selectRaw('sku_id, CAST(raw_mm AS DECIMAL(15,3)) as mm')->whereRaw('CAST(raw_mm AS DECIMAL(15,3)) > 0');
    }

    /** Значения характеристик с общим набором SKU одним запросом. @param Attribute[] $attributes */
    private function facetValues(array $attributes, array|Builder $skus): array
    {
        $values = [];
        DB::query()->fromSub($this->effectiveRows($attributes, $skus), 'facet')
            ->leftJoin('product_attribute_values as val', 'val.id', '=', 'facet.attribute_value_id')
            ->selectRaw('facet.attribute_id, facet.attribute_value_id, facet.custom_value, val.value, val.slug, COUNT(DISTINCT facet.sku_id) as product_count')
            ->groupBy('facet.attribute_id', 'facet.attribute_value_id', 'facet.custom_value', 'val.value', 'val.slug')
            ->get()->each(function ($v) use (&$values) {
                $name = trim((string) ($v->value ?? $v->custom_value));
                if ($name !== '') {
                    $values[$v->attribute_id][] = ['id' => $v->attribute_value_id, 'name' => $name, 'value' => $name,
                        'slug' => $v->slug ?: (Str::slug($name) ?: 'value-'.substr(sha1(mb_strtolower($name)), 0, 12)),
                        'count' => (int) $v->product_count];
                }
            });

        return array_map(fn (array $list) => collect($list)->sortBy('name')->values()->all(), $values);
    }

    /**
     * Aggregate all numeric dimension facets in one SQL round-trip. Each facet
     * keeps its own excluding_self SKU scope, so active dimension filters do
     * not suppress their own alternative values.
     *
     * @return array<string, array{min: ?float, max: ?float, unit: string}>
     */
    private function dimensionRanges(Builder $roots, array $input, array $mandatory): array
    {
        $ranges = [];
        $parts = [];
        $scopes = [];

        foreach (self::DIMENSIONS as $key => $slug) {
            $ranges[$key] = ['min' => null, 'max' => null, 'unit' => 'mm'];
            $attribute = $this->attribute($slug);
            if (! $attribute) {
                continue;
            }

            $parts[] = DB::query()->fromSub($this->numericRows($attribute), 'numeric_dimension')
                ->selectRaw('? as dimension_key, numeric_dimension.sku_id, numeric_dimension.mm', [$key]);
            $scopes[$key] = $this->facetIds($roots, $this->filters($input, $mandatory, $key));
        }

        if ($parts === []) {
            return $ranges;
        }

        $union = array_shift($parts);
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        $bounds = DB::query()->fromSub($union, 'dimension_facets')
            ->where(function ($query) use ($scopes): void {
                foreach ($scopes as $key => $skus) {
                    $query->orWhere(function ($scope) use ($key, $skus): void {
                        $scope->where('dimension_key', $key)
                            ->whereIn('sku_id', is_array($skus) ? $skus : clone $skus);
                    });
                }
            })
            ->groupBy('dimension_key')
            ->selectRaw('dimension_key, MIN(mm) as min_mm, MAX(mm) as max_mm')
            ->get()
            ->keyBy('dimension_key');

        foreach ($ranges as $key => &$range) {
            $row = $bounds->get($key);
            $range['min'] = $row?->min_mm === null ? null : (float) $row->min_mm;
            $range['max'] = $row?->max_mm === null ? null : (float) $row->max_mm;
        }
        unset($range);

        return $ranges;
    }

    private function facetIds(Builder $roots, array $filters): array|Builder
    {
        $filtered = $this->hasPredicates($filters);
        $key = sha1($roots->toSql().json_encode([$roots->getBindings(), $filtered ? $filters : [], $this->applyPricingRules]));
        if (! array_key_exists($key, $this->facetSkuIds)) {
            $query = $filtered ? $this->skus($roots, $filters) : clone $roots;
            $query = $query->reorder()->select('products.id')->setEagerLoads([]);
            $ids = (clone $query)->limit(5001)->pluck('products.id')->all();
            // Bound memory and IN-list size for broad catalogues. Large scopes
            // keep their original SQL subquery rather than truncating results.
            $this->facetSkuIds[$key] = count($ids) <= 5000 ? $ids : $query;
        }
        $value = $this->facetSkuIds[$key];
        return is_array($value) ? $value : clone $value;
    }

    public function meta(Builder $roots, array $input, array $mandatory = []): array
    {
        $meta = ['price' => ['min' => 0, 'max' => 0], 'colors' => [], 'color_elements' => [], 'sizes' => [],
            'attributes' => [], 'manufacturers' => [], 'dimensions' => [], 'facet_mode' => 'excluding_self'];
        $priceSkus = $this->skus($roots, $this->filters($input, $mandatory, 'price'));
        $prices = $priceSkus->selectRaw('MIN(catalog_prices.effective_price) AS min_price, MAX(catalog_prices.effective_price) AS max_price')->first();
        $meta['price'] = ['min' => (float) ($prices?->min_price ?? 0), 'max' => (float) ($prices?->max_price ?? 0)];
        $meta['has_on_sale'] = $this->skus($roots, $this->filters($input, $mandatory, 'on_sale'))
            ->whereColumn('catalog_prices.reference_price', '>', 'catalog_prices.effective_price')->exists();
        $meta['has_sale'] = $meta['has_on_sale'];
        $meta['dimensions'] = $this->dimensionRanges($roots, $input, $mandatory);
        $meta = array_replace($meta, $this->colors->meta(fn (string $except) => $this->facetIds($roots, $this->filters($input, $mandatory, $except))));
        $rootIds = (clone $roots)->reorder()->select('products.id');
        $parentIds = (clone $roots)->reorder()->select('products.parent_product_id');
        $scopeIds = Product::query()->active()->where(fn ($q) => $q->whereIn('id', clone $rootIds)
            ->orWhereIn('id', clone $parentIds))->select('id');
        // Производная таблица: с вложенным IN запрос перебирает весь каталог.
        $usedAttributes = DB::table('product_product_attributes as used')
            ->joinSub($scopeIds, 'scope', 'scope.id', '=', 'used.product_id')
            ->distinct()->pluck('used.attribute_id');
        $listed = [];
        foreach (Attribute::whereIn('id', $usedAttributes)->where('slug', '!=', 'rich-kontent-json')->where(fn ($q) => $q->where('is_filterable', true)
            ->orWhereIn('slug', [Attribute::SLUG_SIZE, Attribute::SLUG_MANUFACTURER]))->orderBy('sort_order')->orderBy('id')->get() as $attribute) {
            $this->attributesBySlug[$attribute->slug] = $attribute;
            if (in_array($attribute->slug, self::DIMENSIONS, true)) {
                continue; // Numeric dimensions have a separate range contract.
            }
            $listed[] = $attribute;
        }
        $groups = [];
        foreach ($listed as $attribute) {
            if (! $attribute->filter_by_search) {
                $filters = $this->filters($input, $mandatory, $attribute->slug);
                $groups[sha1(json_encode($filters))] ??= ['filters' => $filters, 'attributes' => []];
                $groups[sha1(json_encode($filters))]['attributes'][] = $attribute;
            }
        }
        $valuesById = [];
        foreach ($groups as $group) {
            $valuesById += $this->facetValues($group['attributes'], $this->facetIds($roots, $group['filters']));
        }
        foreach ($listed as $attribute) {
            if ($attribute->filter_by_search) {
                $meta['attributes'][] = ['id' => $attribute->id, 'name' => $attribute->name,
                    'slug' => $attribute->slug, 'filter_by_search' => true, 'values' => []];

                continue;
            }
            $values = $valuesById[$attribute->id] ?? [];
            if ($attribute->slug === Attribute::SLUG_SIZE) {
                $meta['sizes'] = $values;
            } elseif ($values !== []) {
                $meta['attributes'][] = ['id' => $attribute->id, 'name' => $attribute->name,
                    'slug' => $attribute->slug, 'filter_by_search' => false, 'values' => $values];
                if ($attribute->slug === Attribute::SLUG_MANUFACTURER) {
                    $meta['manufacturers'] = $values;
                }
            }
        }

        return $meta;
    }
}
