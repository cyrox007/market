<?php

namespace App\Http\Resources;

use App\Helpers\StockCategoryHelper;
use App\Models\Product\Product;
use App\Models\Product\ProductDocument;
use App\Models\Shipping\ShippingLocation;
use App\Services\Inventory\WarehousePriorityResolver;
use App\Services\Inventory\WarehouseStockResolver;
use App\Services\Product\ProductColors;
use App\Services\Product\ProductDescriptionHtml;
use App\Services\Product\ProductRegionRuleService;
use App\Services\Seo\SeoApiTransformer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProductDetailResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Получаем регион из request (если передан)
        $region = null;
        $regionId = $request->get('_region_id');
        if ($regionId) {
            $region = ShippingLocation::find($regionId);
            if (!$region) {
                Log::warning('ProductDetailResource::toArray - Регион не найден по ID', [
                    'region_id' => $regionId,
                    'product_id' => $this->id,
                ]);
            }
        } else {
            Log::debug('ProductDetailResource::toArray - _region_id не передан в request', [
                'product_id' => $this->id,
                'request_keys' => array_keys($request->all()),
            ]);
        }

        if (!$this->relationLoaded('warehouseStocks')) {
            $this->load('warehouseStocks.warehouse');
        }

        $regionRuleService = app(ProductRegionRuleService::class);
        $privateOffers = app(\App\Services\Pricing\PrivateOfferAccess::class)->grants();
        $warehouseStockResolver = app(WarehouseStockResolver::class);

        $isVariant = $this->isVariant();
        $isVariable = $this->isVariable();

        // ВАЖНО: Для вариативных товаров загружаем вариации перед использованием accessors
        if ($isVariable && !$isVariant) {
            if (!$this->relationLoaded('variants')) {
                $this->load([
                    'variants' => function ($query) {
                        $query->active()->with(['attributes']);
                    },
                ]);
            }
        }

        // ВАЖНО: Если это вариация, загружаем родительский продукт для применения правил корзины
        $parentProduct = null;
        if ($isVariant) {
            // Отладочное логирование для проверки вариации
            Log::debug('ProductDetailResource: Определена вариация', [
                'variant_id' => $this->id,
                'variant_sku' => $this->sku,
                'parent_product_id' => $this->parent_product_id,
                'has_parent_relation' => $this->relationLoaded('parentProduct'),
            ]);

            // Загружаем родительский товар, если он еще не загружен
            if (!$this->relationLoaded('parentProduct') && $this->parent_product_id) {
                $this->load([
                    'parentProduct' => function ($query) {
                        // ВАЖНО: Проверяем, что родительский товар активен
                        $query->active();
                    }
                ]);
            }
            $parentProduct = $this->parentProduct;

            // ВАЖНО: Если родительский товар неактивен, вариация не должна отображаться
            $parentIsActive = $parentProduct && (string) $parentProduct->state === \App\Models\Product\Product::ACTIVE;

            if (!$parentProduct || !$parentIsActive) {
                Log::warning('ProductDetailResource: Родительский товар неактивен или не найден', [
                    'variant_id' => $this->id,
                    'parent_product_id' => $this->parent_product_id,
                    'has_parent' => $parentProduct !== null,
                ]);
                return [];
            }

            Log::debug('ProductDetailResource: Родительский товар загружен', [
                'variant_id' => $this->id,
                'parent_product_id' => $parentProduct->id,
                'parent_product_sku' => $parentProduct->sku,
            ]);
        }

        // Источник данных для вариаций на карточке: родитель (опции, категория)
        $sourceProduct = $isVariant && $parentProduct ? $parentProduct : $this->resource;
        if ($sourceProduct->isVariable()) {
            $sourceProduct->loadMissing(['attributes.values', 'variants.attributes.values', 'variants.media']);
        }

        $this->resource->loadMissing(['attributes']);
        $specifications = $this->resource->buildEffectiveSpecificationsForApi();

        if ($specifications === [] && ! $isVariant) {
            $attributes = $sourceProduct->relationLoaded('attributeValues')
                ? $sourceProduct->attributeValues
                : $sourceProduct->attributeValues()->with('attribute')->get();

            foreach ($attributes as $attrValue) {
                $attr = $attrValue->attribute;
                if ($attr) {
                    $specifications[] = [
                        'name' => $attr->name,
                        'value' => $attrValue->value,
                        'slug' => $attr->slug,
                    ];
                }
            }

            if ($this->length || $this->width || $this->height || $this->weight) {
                $specifications[] = ['name' => 'Размеры (ДxШxВ)', 'value' => ($this->length ?? '-') . ' x ' . ($this->width ?? '-') . ' x ' . ($this->height ?? '-') . ' см', 'slug' => 'dimensions'];
                if ($this->weight) {
                    $specifications[] = ['name' => 'Вес', 'value' => $this->weight . ' кг', 'slug' => 'weight'];
                }
            }
        }

        // variation_attributes: список атрибутов с is_use_in_variations и их доступными значениями
        $variationAttributes = [];
        $selectedVariation = [];

        if ($sourceProduct->isVariable()) {
            $attrSlugs = $sourceProduct->getVariationAttributeSlugs();
            foreach ($attrSlugs as $attrSlug) {
                $attr = \App\Models\Product\Attribute::where('slug', $attrSlug)->first();
                if (!$attr) {
                    continue;
                }

                // ГРУППИРУЕМ ЗНАЧЕНИЯ ИЗ ВСЕХ ВАРИАЦИЙ
                $allValues = collect();

                // Проходим по всем вариациям
                foreach ($sourceProduct->variants->filter(fn ($variant) => $variant->getRawOriginal('state') === 'active'
                    && (! $region || $regionRuleService->isVisibleInRegion($sourceProduct, $region, $variant))) as $variant) {
                    $variantAttrs = $variant->getVariationAttributesForApi();
                    foreach ($variantAttrs as $va) {
                        if ($va['attribute_slug'] === $attrSlug) {
                            $allValues->push([
                                'slug' => $va['value_slug'] ?? null,
                                'name' => $va['value_name'] ?? $va['value_slug'] ?? null,
                                'code' => $va['code'] ?? null,
                            ]);
                        }
                    }
                }

                // Убираем дубликаты по slug
                $uniqueValues = $allValues->unique('slug')->values()->toArray();

                if (empty($uniqueValues)) {
                    continue;
                }

                $variationAttributes[] = [
                    'attribute_slug' => $attr->slug,
                    'attribute_name' => $attr->name,
                    'type' => $attr->type ?? null,
                    'values' => $uniqueValues,
                    'is_multiple' => (bool) $attr->is_multiple, // 👈 ДОБАВЛЯЕМ ФЛАГ!
                ];
            }

            // selected_variation: для вариации — из её variantAttributeValues; для родителя — из самой дешёвой вариации
            if ($isVariant) {
                $selectedVariation = $this->resource->getVariationAttributesForApi();
            }
        }

        // ВАЖНО: Для вариативных товаров возвращаем все вариации
        // Фронтенд будет сравнивать цвет и размер с каждой вариацией
        $variants = [];
        $colorVariants = null;
        $productColors = app(ProductColors::class);
        $deliveryDays = null;
        $productPriceFromCheapestVariant = null;
        $skuFromCheapestVariant = null;

        if ($sourceProduct->isVariable()) {
            $sourceProduct->loadMissing(['variants.attributes.values', 'variants.media', 'media', 'taxons']);
            $allVariants = $sourceProduct->variants;
            $allVariants = $allVariants->filter(fn ($variant) => $variant->getRawOriginal('state') === 'active');
            if ($region) {
                $allVariants = $allVariants->filter(fn ($variant) => $regionRuleService->isVisibleInRegion($sourceProduct, $region, $variant));
            }
            app(\App\Services\Pricing\PricingEngine::class)->preload($allVariants->pluck('id')->all(), $region);
            $colorVariants = $allVariants->values()->loadMissing(ProductColors::EAGER);

            $variants = $allVariants->map(function ($variant) use ($region, $regionRuleService, $warehouseStockResolver, $sourceProduct, $productColors, $privateOffers) {
                $variantPrice = $regionRuleService->getPriceForRegion($sourceProduct, $region, $variant);

                $variant->setRelation('parentProduct', (clone $sourceProduct)->unsetRelation('variants'));
                $variantSpecs = $variant->buildEffectiveSpecificationsForApi();
                $rawVariantStock = $warehouseStockResolver->resolveForProduct($variant, $region);
                $variantStock = $rawVariantStock === null ? null : (int) round((float) $rawVariantStock);
                $kitQuote = null;
                if ($sourceProduct->is_sellable_bundle) {
                    try {
                        $kitQuote = app(\App\Services\Product\SellableBundle::class)
                            ->quote((int) $sourceProduct->id, (int) $variant->id, 1, $region);
                        $variantStock = app(\App\Services\Product\SellableBundle::class)
                            ->availableSets($kitQuote['items']);
                        $variantPrice = $kitQuote['subtotal'];
                    } catch (\Illuminate\Validation\ValidationException $error) {
                        // Incomplete or stale variants are visible for selection, but cannot be sold.
                        $variantStock = 0;
                        $variantPrice = 0;
                    }
                }

                return [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'slug' => $variant->slug,
                    'parent_id' => $sourceProduct->id,
                    'url' => '/product/'.$variant->slug,
                    'sku' => $variant->sku,
                    'external_id' => $variant->external_id,
                    'price' => $variantPrice,
                    'private_offer_id' => $privateOffers->get($variant->id)?->id,
                    'old_price' => $sourceProduct->is_sellable_bundle
                        ? null : app(\App\Services\Pricing\PricingEngine::class)->oldPrice($variant, $region, $variantPrice),
                    'stock' => $variantStock,
                    'stock_known' => $sourceProduct->is_sellable_bundle || $rawVariantStock !== null,
                    'is_bundle_configured' => $kitQuote !== null,
                    'bundle_components' => $kitQuote === null ? [] : $kitQuote['priced_components'],
                    'stock_label' => $variantStock === null ? null : StockCategoryHelper::formatStockDisplay($variantStock),
                    'in_stock' => $variantStock > 0,
                    'available_to_order' => $sourceProduct->is_sellable_bundle
                        ? ($kitQuote !== null && app(\App\Services\Product\SellableBundle::class)->canOrder($kitQuote['items'])) : $warehouseStockResolver->availableToOrder($variant, $region),
                    'variation_attributes' => $variant->getVariationAttributesForApi(),
                    'images' => $variant->images_urls ?: $sourceProduct->images_urls,
                    'description' => app(ProductDescriptionHtml::class)->forStorefront($variant->getEffectiveDescription()),
                    //'excerpt' => $variant->excerpt,
                    'specifications' => $variantSpecs !== [] ? $this->orderSpecifications($variantSpecs) : null,
                    'colors' => $productColors->rows($variant),
                ];
            })->values()->toArray();

            if (!$isVariant && !empty($variants)) {
                $eligibleVariants = $sourceProduct->is_sellable_bundle
                    ? collect($variants)->where('is_bundle_configured', true)
                    : collect($variants);
                $cheapest = $eligibleVariants->sortBy('price')->first();
                if ($cheapest) {
                    $productPriceFromCheapestVariant = (float) $cheapest['price'];
                    $skuFromCheapestVariant = $cheapest['sku'] ?? '';
                    $selectedVariation = $cheapest['variation_attributes'] ?? [];
                }
            }

            // Получаем срок доставки из правил
            if ($region) {
                $deliveryDays = $regionRuleService->getDeliveryDaysForRegion($this->resource, $region);
            }
        }

        // УПРОЩЕННАЯ ЛОГИКА: Применяем правила для цены товара
        // Для вариаций: передаем родительский товар и саму вариацию
        // Для обычных товаров: передаем сам товар
        // ПРЯМОЕ ОБРАЩЕНИЕ К АТРИБУТАМ МОДЕЛИ для гарантии получения правильного значения
        $basePrice = (float) ($this->attributes['price'] ?? $this->price ?? 0);
        $productPrice = $basePrice;

        if ($region) {
            if ($isVariant && $parentProduct) {
                // Для вариации: правила применяются к цене вариации с учетом родительского товара
                // ВАЖНО: Передаем $this->resource (саму вариацию) как третий параметр
                $productPrice = $regionRuleService->getPriceForRegion($parentProduct, $region, $this->resource);

                // Отладочный вывод для проверки применения правил
                Log::debug('ProductDetailResource: Применение правил для вариации', [
                    'variant_id' => $this->id,
                    'variant_sku' => $this->attributes['sku'] ?? $this->sku ?? '',
                    'variant_price_from_attributes' => $this->attributes['price'] ?? 'NOT_SET',
                    'variant_price_from_accessor' => $this->price ?? 'NOT_SET',
                    'base_price' => $basePrice,
                    'price_with_rules' => $productPrice,
                    'region_id' => $region->id,
                    'region_name' => $region->name,
                    'parent_product_id' => $parentProduct->id,
                    'parent_product_sku' => $parentProduct->sku,
                    'has_rules_applied' => $productPrice !== $basePrice,
                    'variant_passed_to_service' => $this->resource->id,
                ]);
            } else {
                // Для обычного товара — цена из модели; для вариативного — уже подставлена из самой дешёвой вариации
                $basePrice = (float) $this->price;
                if ($productPriceFromCheapestVariant !== null) {
                    $productPrice = $productPriceFromCheapestVariant;
                } else {
                    $productPrice = $regionRuleService->getPriceForRegion($this->resource, $region, null);
                }

                // Отладочный вывод для обычного товара
                Log::debug('ProductDetailResource: Применение правил для товара', [
                    'product_id' => $this->id,
                    'product_sku' => $this->sku,
                    'base_price' => $basePrice,
                    'price_with_rules' => $productPrice,
                    'region_id' => $region->id,
                    'region_name' => $region->name,
                    'has_rules_applied' => $productPrice !== $basePrice,
                ]);
            }
        } else {
            // Без региона: для вариативного товара используем цену самой дешёвой вариации
            $productPrice = $regionRuleService->getPriceForRegion($parentProduct ?? $this->resource, null, $isVariant ? $this->resource : null);
            if ($productPriceFromCheapestVariant !== null) {
                $productPrice = $productPriceFromCheapestVariant;
            }
            Log::debug('ProductDetailResource: Регион не передан, используется базовая цена', [
                'product_id' => $this->id,
                'is_variant' => $isVariant,
                'price' => $productPrice,
            ]);
        }

        // A virtual kit offer has no independent price or warehouse stock.
        $kitCurrentVariant = ($isVariant && $sourceProduct->is_sellable_bundle)
            ? collect($variants)->firstWhere('id', $this->id) : null;

        // Получаем срок доставки для невариативных товаров
        if (!$isVariable && $region) {
            if ($isVariant && $parentProduct) {
                // Для вариации: передаем родительский товар и саму вариацию
                $deliveryDays = $regionRuleService->getDeliveryDaysForRegion($parentProduct, $region, $this->resource);
            } else {
                // Для обычного товара
                $deliveryDays = $regionRuleService->getDeliveryDaysForRegion($this->resource, $region);
            }
        }

        // УПРОЩЕННАЯ ЛОГИКА: Всегда возвращаем данные напрямую
        // Для вариаций: sku и price берутся из самой вариации (с применением правил для цены)
        // ВАЖНО: Для вариаций всегда используем sku самой вариации, а не родительского товара
        // ПРЯМОЕ ОБРАЩЕНИЕ К АТРИБУТАМ МОДЕЛИ. Для вариативного товара — sku самой дешёвой вариации
        $sku = $skuFromCheapestVariant !== null && $skuFromCheapestVariant !== ''
            ? $skuFromCheapestVariant
            : ($this->attributes['sku'] ?? $this->sku ?? '');

        // Если это вариация и SKU пустой, проверяем родительский товар (но это не должно происходить)
        if ($isVariant && empty($sku) && $parentProduct) {
            Log::warning('ProductDetailResource: SKU вариации пустой, используем родительский', [
                'variant_id' => $this->id,
                'parent_sku' => $parentProduct->sku,
            ]);
            // НЕ используем родительский SKU - это ошибка данных
        }

        // Отладочный вывод для проверки данных вариации
        if ($isVariant) {
            Log::debug('ProductDetailResource для вариации - ФИНАЛЬНЫЕ ДАННЫЕ', [
                'variant_id' => $this->id,
                'variant_sku_final' => $sku,
                'variant_sku_from_attributes' => $this->attributes['sku'] ?? 'NOT_SET',
                'variant_sku_from_accessor' => $this->sku ?? 'NOT_SET',
                'variant_base_price' => $basePrice,
                'variant_price_with_rules' => $productPrice,
                'price_changed' => $productPrice !== $basePrice,
                'region_id' => $region?->id,
                'region_name' => $region?->name,
                'parent_product_id' => $this->parent_product_id,
                'has_parent' => $parentProduct !== null,
                'parent_sku' => $parentProduct?->sku ?? 'NO_PARENT',
                'is_variant_check' => $this->isVariant(),
            ]);
        }

        $rawStock = $warehouseStockResolver->resolveForProduct($this->resource, $region);
        $resolvedStock = (int) round((float) ($rawStock ?? 0));
        $inStock = $resolvedStock > 0;

        // Для вариативного родителя: в наличии, если доступна хотя бы одна вариация
        if ($isVariable && ! $isVariant && ! empty($variants)) {
            $inStock = collect($variants)->contains(fn(array $variant): bool => (bool) ($variant['in_stock'] ?? false));
            if (! $inStock) {
                $resolvedStock = 0;
            } else {
                $resolvedStock = (int) collect($variants)
                    ->filter(fn(array $variant): bool => (bool) ($variant['in_stock'] ?? false))
                    ->sum(fn(array $variant): int => (int) ($variant['stock'] ?? 0));
            }
        }

        // The virtual offer has no warehouse stock. Its global availability
        // comes from each physical component, potentially at different sources.
        if ($sourceProduct->is_sellable_bundle && $sourceProduct->isVariable() && $isVariant) {
            $resolvedStock = (int) ($kitCurrentVariant['stock'] ?? 0);
            $rawStock = $resolvedStock;
            $inStock = $resolvedStock > 0;
        }

        // Детализация остатков по складам
        $stocks = [];
        if ($this->relationLoaded('warehouseStocks')) {
            $stocks = $this->warehouseStocks->map(function ($stock) {
                return [
                    'warehouse_id' => $stock->warehouse_id,
                    'warehouse_name' => $stock->warehouse->name ?? 'Склад #' . $stock->warehouse_id,
                    'quantity' => (int) $stock->quantity,
                ];
            })->values()->toArray();
        }

        if ($sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()) {
            $stocks = []; // Never present the virtual SKU as a stock source.
        }
        $stockLabel = StockCategoryHelper::formatStockDisplay($resolvedStock);

        $priority = app(WarehousePriorityResolver::class)->resolve($this->resource, $region);
        if ($sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()) {
            $priority['nearest_stock'] = null;
            $priority['nearest_warehouse_name'] = null;
            $priority['nearest_distance_km'] = null;
            $priority['stocks'] = [];
        }
        if ($sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()) {
            $productPrice = $kitCurrentVariant['price'] ?? $productPriceFromCheapestVariant ?? 0;
        }
        $simpleKit = $sourceProduct->is_sellable_bundle && ! $sourceProduct->isVariable();
        if ($simpleKit) {
            try {
                $simpleQuote = app(\App\Services\Product\SellableBundle::class)->quote((int) $sourceProduct->id, null, 1, $region);
                $productPrice = $simpleQuote['subtotal'];
                $rawStock = $resolvedStock = app(\App\Services\Product\SellableBundle::class)->availableSets($simpleQuote['items']);
                $inStock = $resolvedStock > 0;
            } catch (\Illuminate\Validation\ValidationException $error) {
                $productPrice = 0;
                $rawStock = $resolvedStock = 0;
                $inStock = false;
            }
        }
        $effectiveOldPrice = $sourceProduct->is_sellable_bundle
            ? null : (isset($cheapest) ? ($cheapest['old_price'] ?? null) : app(\App\Services\Pricing\PricingEngine::class)->oldPrice($this->resource, $region, $productPrice));
        $displayCategories = $this->taxons->isNotEmpty() ? $this->taxons : $sourceProduct->taxons;

        // Aggregate only the currently visible offers, outside the cached product model.
        $reviewOfferIds = array_values(array_unique([$this->id, ...array_column($variants, 'id')]));
        try {
            $externalReviewCounts = app(\App\Services\Catalog\Transfer\OzonSelectedReviewRead::class)
                ->countsForOffers($reviewOfferIds);
        } catch (\Illuminate\Database\QueryException $error) {
            report($error);
            // An unavailable aggregate is unknown, not zero; do not take down the product page.
            $externalReviewCounts = [];
        }
        try {
            $unifiedRatings = app(\App\Services\Catalog\Transfer\UnifiedRatingSummary::class)->forOffers($reviewOfferIds, $externalReviewCounts);
        } catch (\Illuminate\Database\QueryException $error) {
            report($error);
            $unifiedRatings = [];
        }
        foreach ($variants as &$variant) {
            $variant['review_summary'] = $unifiedRatings[$variant['id']] ?? null;
            $variant['selected_reviews_count'] = $externalReviewCounts[$variant['id']] ?? null;
        }
        unset($variant);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'sku' => $sku, // ВАЖНО: Для вариаций это артикул вариации
            'article' => $sku,
            'external_id' => $this->external_id,
            'price' => $productPrice, // ВАЖНО: Цена с применением правил корзины
            'private_offer_id' => $privateOffers->get($this->id)?->id,
            'old_price' => $effectiveOldPrice,
            'delivery_days' => $deliveryDays,
            'delivery_days_source' => 'warehouse_fulfillment',
            'delivery_quote_endpoint' => '/api/v1/shipping/quote',
            'discount_percent' => $effectiveOldPrice !== null && $effectiveOldPrice > $productPrice ? (int) round((1 - $productPrice / $effectiveOldPrice) * 100) : null,
            // Для детальной карточки: изображения по умолчанию в HD, с fallback на оригиналы
            'images' => $this->images_hd_urls ?: ($this->images_urls ?: $sourceProduct->images_hd_urls ?: $sourceProduct->images_urls),
            'main_image' => $this->image_hd_url ?: $this->main_image_url ?: $sourceProduct->image_hd_url ?: $sourceProduct->main_image_url,
            'main_image_fullhd' => $this->image_fullhd_url ?: $this->main_image_url ?: $sourceProduct->image_fullhd_url ?: $sourceProduct->main_image_url,
            'thumbnail' => $this->thumbnail_url ?: $sourceProduct->thumbnail_url,
            'in_stock' => $sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()
                ? ($kitCurrentVariant ? $kitCurrentVariant['in_stock'] : collect($variants)->contains('in_stock', true))
                : $inStock,
            'stock' => $sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()
                ? ($kitCurrentVariant ? $kitCurrentVariant['stock'] : null)
                : ($rawStock === null ? null : $resolvedStock),
            'stock_known' => $sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()
                ? (bool) $kitCurrentVariant : $rawStock !== null,
            'stock_scope' => $region || ($request->attributes->get('warehouse_destination')['specified'] ?? false) ? 'destination' : 'global',
            'available_to_order' => $sourceProduct->is_sellable_bundle && $sourceProduct->isVariable()
                ? ($kitCurrentVariant ? $kitCurrentVariant['available_to_order'] : collect($variants)->contains('available_to_order', true))
                : ($simpleKit ? (isset($simpleQuote) && app(\App\Services\Product\SellableBundle::class)->canOrder($simpleQuote['items'])) : $warehouseStockResolver->availableToOrder($this->resource, $region)),
            'nearest_distance_km' => $priority['nearest_distance_km'],
            'nearest_stock' => $priority['nearest_stock'],
            'nearest_warehouse_name' => $priority['nearest_warehouse_name'],
            'local_store' => ($localStore = app(\App\Services\Inventory\LocalStoreResolver::class)
                ->resolve($request->attributes->get('warehouse_destination', [])))
                ? new StoreResource($localStore) : null,
            'stocks' => $priority['stocks'],
            'stock_label' => $stockLabel,
            'backorder' => (bool) $this->backorder,
            'rating' => $this->rating ?? 4.8,
            'reviews_count' => $this->reviews_count ?? 0,
            'selected_reviews_count' => $externalReviewCounts[$this->id] ?? null,
            'review_summary' => $unifiedRatings[$this->id] ?? null,
            'description' => app(ProductDescriptionHtml::class)->forStorefront($this->resource->getEffectiveDescription()),
            //'excerpt' => $this->excerpt,
            'is_variable' => $isVariable,
            'is_variant' => $isVariant,
            'is_sellable_bundle' => (bool) $sourceProduct->is_sellable_bundle,
            'is_bundle_configured' => ! $sourceProduct->is_sellable_bundle ? null
                : ($simpleKit ? isset($simpleQuote) : ($kitCurrentVariant['is_bundle_configured'] ?? collect($variants)->contains('is_bundle_configured', true))),
            'units_sold' => (int) ($this->units_sold ?? 0),
            // A variable root has no physical components. Every selected offer owns them.
            'sellable_bundle_components' => $sourceProduct->is_sellable_bundle
                ? ($sourceProduct->isVariable()
                    ? ($kitCurrentVariant['bundle_components'] ?? [])
                    : collect($simpleQuote['priced_components'] ?? [])->map(fn ($row) => ['id' => $row['product_id'], ...$row])->all())
                : [],
            'parent_id' => $this->when($isVariant, $this->parent_product_id),
            'variants' => $variants, // ВАЖНО: Все вариации для сравнения на фронтенде
            'category' => $this->when(
                $displayCategories->isNotEmpty(),
                fn() => $displayCategories->first() ? [
                    'id' => $displayCategories->first()->id,
                    'name' => $displayCategories->first()->name,
                    'slug' => $displayCategories->first()->slug ?? Str::slug($displayCategories->first()->name),
                ] : null
            ),
            'categories' => CategoryResource::collection($displayCategories),
            'specifications' => $this->orderSpecifications($specifications),
            'variation_attributes' => $variationAttributes,
            'selected_variation' => $selectedVariation,
            'seo' => SeoApiTransformer::forModel($this->resource),
            'documents' => $this->documentsForApi($sourceProduct),
            'colors' => $productColors->rows($this->resource),
            'palette' => $sourceProduct->isVariable() ? $productColors->palette($sourceProduct, $colorVariants) : [],
            'color_options' => $sourceProduct->isVariable() ? $productColors->options($sourceProduct, $colorVariants) : [],
            'selected_color_options' => $this->resource->isVariant() ? (object) $productColors->selected($this->resource) : null,
        ];
    }

    /**
     * Документы общего товара: у торгового предложения своих нет.
     */
    /** @param list<array{name: string, value: string, slug: string}> $specifications */
    private function orderSpecifications(array $specifications): array
    {
        $priority = static function (array $specification): int {
            $slug = $specification['slug'];
            if (in_array($slug, ['brand', 'brend'], true) || mb_strtolower(trim($specification['name'])) === 'бренд') {
                return 0;
            }

            return match ($slug) {
                \App\Models\Product\Attribute::SLUG_MANUFACTURER => 1,
                'dimensions' => 2,
                'weight' => 3,
                \App\Models\Product\Attribute::SLUG_VARIANT => 4,
                default => 5,
            };
        };

        usort($specifications, static fn (array $a, array $b): int => $priority($a) <=> $priority($b));

        return $specifications;
    }

    private function documentsForApi(Product $product): array
    {
        $product->loadMissing('documents.media');

        return $product->documents
            ->where('is_published', true)
            ->map(function (ProductDocument $document): ?array {
                $file = $document->file();
                if ($file === null) {
                    return null;
                }

                return [
                    'id' => $document->id,
                    'title' => filled($document->title) ? $document->title : $file->name,
                    'url' => $file->getUrl(),
                    'file_name' => $file->file_name,
                    'mime_type' => $file->mime_type,
                    'extension' => strtolower((string) $file->extension),
                    'size' => (int) $file->size,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
