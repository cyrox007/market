<?php

namespace App\Http\Resources;

use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Services\Inventory\WarehouseStockResolver;
use App\Services\Product\ProductColors;
use App\Services\Product\ProductRegionRuleService;
use App\Services\Product\ProductVariationAttributeService;
use App\Services\Seo\SeoApiTransformer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Str;

class ProductResource extends JsonResource
{
    public static function collection($resource)
    {
        $products = $resource instanceof AbstractPaginator ? $resource->getCollection() : $resource;
        $colors = app(ProductColors::class);
        $colors->preload($products);
        $colors->preloadCatalogPalettes($products);

        return parent::collection($resource);
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Регион: используем предзагруженный объект из request (избегаем N+1 find на каждый товар в списке)
        $region = $request->get('_region');
        if (!$region && $regionId = $request->get('_region_id')) {
            $region = ShippingLocation::find($regionId);
        }

        if (!$this->relationLoaded('warehouseStocks')) {
            $this->load('warehouseStocks.warehouse');
        }

        $regionRuleService = app(ProductRegionRuleService::class);
        $variationAttributeService = app(ProductVariationAttributeService::class);
        $warehouseStockResolver = app(WarehouseStockResolver::class);
        $ruleProduct = $this->isVariant() ? ($this->resource->parentProduct ?? $this->resource) : $this->resource;
        $ruleVariant = $this->isVariant() ? $this->resource : null;

        // Для вариативных товаров получаем минимальную цену из вариаций
        $price = (float) $this->price;
        $oldPrice = $this->original_price ? (float) $this->original_price : null;
        $firstAvailableVariantId = null;
        $kitRoot = $this->isVariant() ? $this->resource->parentProduct : $this->resource;
        $isVariableKit = $kitRoot?->isVariable() && (bool) $kitRoot->is_sellable_bundle;
        $isSimpleKit = ! $this->isVariant() && ! $this->isVariable() && (bool) $this->is_sellable_bundle;
        $kitAvailableSets = 0;
        $bundleConfigured = null;
        $deliveryDays = null;
        $defaultColorOptions = null;
        $defaultSize = null;

        if ($this->isVariable()) {
            // Загружаем варианты, если они не загружены
            $variants = $this->relationLoaded('variants')
                ? $this->variants
                : $this->variants()->active()->orderBy('id')->get();
            $variants = $variants->filter(fn ($variant) => $variant->getRawOriginal('state') === 'active');
            if ($request->attributes->has('matching_sku_ids')) {
                $variants = $variants->whereIn('id', $request->attributes->get('matching_sku_ids'));
            }

            if ($variants->isNotEmpty()) {
                // Применяем правила для каждой вариации и находим минимальную цену
                $variantsWithPrices = $variants->map(function ($variant) use ($region, $regionRuleService, $isVariableKit) {
                    if ($isVariableKit) {
                        try {
                            $kit = app(\App\Services\Product\SellableBundle::class)
                                ->quote((int) $this->id, (int) $variant->id, 1, $region);
                            $sets = app(\App\Services\Product\SellableBundle::class)
                                ->availableSets($kit['items']);
                            return ['variant' => $variant, 'price' => $kit['subtotal'], 'sets' => $sets];
                        } catch (\Illuminate\Validation\ValidationException $error) {
                            return ['variant' => $variant, 'price' => null, 'sets' => 0];
                        }
                    }
                    return ['variant' => $variant,
                        'price' => $regionRuleService->getPriceForRegion($this->resource, $region, $variant)];
                });
                $pricedVariants = $variantsWithPrices->filter(fn ($row) => $row['price'] !== null);
                if ($isVariableKit) { $bundleConfigured = $pricedVariants->isNotEmpty(); }
                $minPrice = $pricedVariants->min('price');
                if ($minPrice !== null) {
                    $price = (float) $minPrice;
                }

                // Цвет и коммерческий размер берём только из канонических атрибутов вариации.
                // length/width/height остаются физическими габаритами и не участвуют в выборе размера.
                $cheapestEntry = $pricedVariants->where('price', $minPrice)->first();
                if ($cheapestEntry) {
                    $oldPrice = $isVariableKit ? null
                        : app(\App\Services\Pricing\PricingEngine::class)->oldPrice($cheapestEntry['variant'], $region, (float) $minPrice);
                    $selected = $variationAttributeService->selectedForVariant($cheapestEntry['variant']);
                    $defaultColorOptions = (object) app(ProductColors::class)->selected($cheapestEntry['variant']);
                    $defaultSize = $selected['size'];
                }

                // Получаем срок доставки из правил (берем первый доступный)
                if ($region) {
                    $deliveryDays = $regionRuleService->getDeliveryDaysForRegion($this->resource, $region);
                }
                // Получаем ID первого доступного варианта (in_stock = true и stock > 0)
                if ($isVariableKit) {
                    $kitAvailableSets = (int) $variantsWithPrices->max('sets');
                    $firstAvailableVariant = $variantsWithPrices
                        ->filter(fn ($row) => ($row['sets'] ?? 0) > 0)
                        ->sortBy(fn ($row) => $row['variant']->id)
                        ->first()['variant'] ?? null;
                } else {
                    $firstAvailableVariant = $variants
                        ->filter(fn ($variant) => ($warehouseStockResolver->resolveForProduct($variant, $region) ?? 0) > 0)
                        ->sortBy('id')
                        ->first();
                }
                if ($firstAvailableVariant) {
                    $firstAvailableVariantId = $firstAvailableVariant->id;
                }
            }
        }

        $isListView = (bool) $request->get('_list_view', false);
        $regionalIds = $request->attributes->get('available_in_region_ids');

        // The list returns real SKU colors and a batch-loaded palette of all
        // active siblings (including siblings outside the current page).
        $colors = app(ProductColors::class)->rows($this->resource);
        $palette = $this->resource->relationLoaded('catalogColorPalette')
            ? $this->resource->getRelation('catalogColorPalette')
            : app(ProductColors::class)->palette($this->resource);

        // В режиме списка не грузим и не сериализуем полные характеристики — снижает размер ответа и нагрузку
        $specifications = [];
        $specificationNames = [];
        if (!$isListView) {
            $attributes = collect();
            if ($this->relationLoaded('attributeValues')) {
                $attributes = $this->attributeValues;
            } else {
                $attributes = $this->attributeValues()->with('attribute')->get();
            }
            foreach ($attributes as $attrValue) {
                $attr = $attrValue->attribute;
                if ($attr) {
                    $specifications[$attr->slug] = $attrValue->value;
                    $specificationNames[$attr->slug] = $attr->name;
                }
            }
        }

        // Применяем правила для невариативных товаров
        if (!$this->isVariable() && ! $isVariableKit) {
            $price = $regionRuleService->getPriceForRegion($ruleProduct, $region, $ruleVariant);
            $oldPrice = app(\App\Services\Pricing\PricingEngine::class)->oldPrice($this->resource, $region, $price);
            $deliveryDays = $regionRuleService->getDeliveryDaysForRegion($ruleProduct, $region, $ruleVariant);
        }

        if (($isVariableKit && $this->isVariant()) || $isSimpleKit) {
            try {
                $kit = app(\App\Services\Product\SellableBundle::class)->quote((int) $kitRoot->id, $isSimpleKit ? null : (int) $this->id, 1, $region);
                $bundleConfigured = true;
                $price = $kit['subtotal'];
                $kitAvailableSets = app(\App\Services\Product\SellableBundle::class)->availableSets($kit['items']);
            } catch (\Illuminate\Validation\ValidationException $error) {
                $bundleConfigured = false;
                $price = 0;
                $kitAvailableSets = 0;
            }
            $oldPrice = null;
        }

        // Проверяем видимость товара в регионе
        $isVisibleInRegion = true;
        if ($region) {
            $isVisibleInRegion = $regionRuleService->isVisibleInRegion($ruleProduct, $region, $ruleVariant);
        }

        // Физические характеристики — в списке не включаем для уменьшения payload
        if (!$isListView && ($this->length || $this->width || $this->height || $this->weight)) {
            $specifications['dimensions'] = ($this->length ?? '-') . ' x ' . ($this->width ?? '-') . ' x ' . ($this->height ?? '-') . ' см';
            $specificationNames['dimensions'] = 'Размеры (ДxШxВ)';
            if ($this->weight) {
                $specifications['weight'] = $this->weight . ' кг';
                $specificationNames['weight'] = 'Вес';
            }
        }

        // For a concrete SKU the priority resolver already reads exactly the
        // eligible, reservation-adjusted stocks used by resolveForProduct.
        // Reuse that live result within the card, never across requests.
        $isConcreteSku = ! $this->isVariable() || $this->isVariant();
        $stocks = ($isVariableKit || $isSimpleKit)
            ? []
            : app(\App\Services\Inventory\WarehousePriorityResolver::class)->resolve($this->resource, $region)['stocks'];
        $resolvedStock = ($isVariableKit || $isSimpleKit)
            ? $kitAvailableSets
            : ($isConcreteSku
                ? (float) array_sum(array_column($stocks, 'quantity'))
                : $warehouseStockResolver->resolveForProduct($this->resource, $region));
        $imageOwner = $this->resource;
        $imageMedia = $imageOwner->getFirstMedia('images');
        if (! $imageMedia && $this->isVariant()) {
            $imageOwner = $this->resource->parentProduct;
            $imageMedia = $imageOwner?->getFirstMedia('images');
        }
        if (! $imageMedia && $this->isVariable() && ! $this->isVariant()) {
            $imageVariants = $this->relationLoaded('variants')
                ? $this->variants
                : $this->variants()->active()->with('media')->orderBy('id')->get();
            foreach ($imageVariants->filter(fn ($variant) => $variant->getRawOriginal('state') === 'active')->sortBy('id') as $variant) {
                if ($imageMedia = $variant->getFirstMedia('images')) {
                    $imageOwner = $variant;
                    break;
                }
            }
        }
        $thumbnail = $imageMedia?->getAvailableUrl(['thumb']);
        $cardGallery = $imageMedia && $request->attributes->get('include_catalog_card_gallery')
            ? $this->catalogCardGallery($imageOwner, $thumbnail)
            : [];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'sku' => $this->sku,
            'parent_id' => $this->isVariant() ? $this->parent_product_id : null,
            'manufacturer' => app(\App\Services\Product\ProductManufacturer::class)->value($this->resource),
            'price' => $price,
            'delivery_days' => $deliveryDays,
            'delivery_days_source' => 'warehouse_fulfillment',
            'delivery_quote_endpoint' => '/api/v1/shipping/quote',
            'old_price' => $oldPrice,
            'discount_percent' => $oldPrice !== null && $oldPrice > $price ? (int) round((1 - $price / $oldPrice) * 100) : null,
            // Для списков: image — основное изображение (оригинал), thumbnail — миниатюра,
            // дополнительные сжатые варианты: image_hd и image_fullhd
            'image' => $imageMedia?->getUrl(),
            'image_hd' => $isListView ? null : $imageMedia?->getAvailableUrl(['hd']),
            'image_fullhd' => $isListView ? null : $imageMedia?->getAvailableUrl(['fullhd']),
            'thumbnail' => $thumbnail,
            ...($cardGallery ? ['card_gallery' => $cardGallery] : []),
            'in_stock' => $resolvedStock > 0,
            'available_in_region' => $regionalIds === null ? null : in_array($this->id, $regionalIds, true),
            'available_to_order' => ($isVariableKit || $isSimpleKit) ? ($kitAvailableSets > 0 || (isset($kit) && app(\App\Services\Product\SellableBundle::class)->canOrder($kit['items'])))
                : $warehouseStockResolver->availableToOrder($this->resource, $region, $isConcreteSku ? $stocks !== [] : null),
            'stock_scope' => $region || ($request->attributes->get('warehouse_destination')['specified'] ?? false) ? 'destination' : 'global',
            'stock' => $resolvedStock,
            'stock_known' => $resolvedStock !== null,
            'nearest_distance_km' => $this->getAttributes()['nearest_distance_km'] ?? null,
            'distance_type' => 'straight_line',
            'stocks' => $stocks,
            'rating' => $this->rating ?? 0,
            ...($request->attributes->has('catalog_unified_ratings') ? [
                'review_summary' => $isConcreteSku && $isVisibleInRegion
                    ? ($request->attributes->get('catalog_unified_ratings')[$this->id] ?? null) : null,
            ] : []),
            'reviews_count' => $this->reviews_count ?? 0,
            // Native aggregates remain untouched, and external counts belong
            // only to the exact visible SKU on this serialized listing page.
            ...($request->attributes->has('catalog_selected_review_counts') ? [
                'selected_reviews_count' => $isConcreteSku && $isVisibleInRegion
                    ? ($request->attributes->get('catalog_selected_review_counts')[$this->id] ?? null) : null,
            ] : []),
            'is_variable' => $this->isVariable(),
            'is_variant' => $this->isVariant(),
            'is_sellable_bundle' => (bool) $kitRoot?->is_sellable_bundle,
            'is_bundle_configured' => $bundleConfigured,
            'units_sold' => (int) ($this->units_sold ?? 0),
            'first_available_variant_id' => $firstAvailableVariantId,
            'default_color_options' => $isListView ? null : $defaultColorOptions,
            'default_size' => $isListView ? null : $defaultSize,
            'colors' => $colors,
            'palette' => $palette,
            'specifications' => $specifications,
            'specification_names' => $specificationNames,
            'backorder' => (bool) $this->backorder,
            'category' => $this->when(
                $this->relationLoaded('taxons') && $this->taxons->isNotEmpty(),
                fn() => $this->taxons->first() ? [
                    'id' => $this->taxons->first()->id,
                    'name' => $this->taxons->first()->name,
                    'slug' => $this->taxons->first()->slug ?? Str::slug($this->taxons->first()->name),
                ] : null
            ),
            'categories' => $this->when(
                $this->relationLoaded('taxons') && $this->taxons->isNotEmpty(),
                fn () => $this->taxons->map(fn ($taxon) => [
                    'id' => $taxon->id,
                    'name' => $taxon->name,
                    'slug' => $taxon->slug ?? Str::slug($taxon->name),
                ])->values()
            ),
            //'excerpt' => $this->excerpt,
            'is_visible_in_region' => $isVisibleInRegion,
            'seo' => $isListView ? null : SeoApiTransformer::forModel($this->resource),
        ];
    }

    /** @return list<string> */
    private function catalogCardGallery(Product $imageOwner, ?string $thumbnail): array
    {
        // Галерея использует только заранее загруженные медиа владельца обложки.
        if (! $imageOwner->relationLoaded('media')) {
            return [];
        }

        $urls = [];
        foreach ($imageOwner->getOrderedGalleryMedia() as $media) {
            // Отсутствие сгенерированного thumb не должно выдавать тяжёлый оригинал.
            if (! $media->hasGeneratedConversion('thumb')) {
                continue;
            }

            $url = $media->getUrl('thumb');
            if ($url !== $thumbnail && $url !== '') {
                $urls[$url] = $url;
            }
            if (count($urls) === 5) {
                break;
            }
        }

        return array_values($urls);
    }
}
