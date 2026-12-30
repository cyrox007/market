<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductDetailResource;
use App\Http\Resources\ProductResource;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductCollection;
use App\Models\Product\Room;
use App\Models\Shipping\ShippingLocation;
use App\Services\Inventory\RegionalAvailability;
use App\Services\Product\ProductRegionRuleService;
use App\Services\Product\ProductVariantSelector;
use App\Services\Product\CatalogFilterMetaCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * @OA\Tag(
 *     name="Products",
 *     description="Работа с товарами и каталогом"
 * )
 */
class ProductController extends Controller
{
    public function __construct(
        protected ProductRegionRuleService $regionRuleService,
        protected ProductVariantSelector $variantSelector,
    ) {
    }

    /**
     * Получить локацию доставки из запроса
     * Возвращает null если локация не передана или не найдена
     *
     * ВАЖНО: Правила применяются к локации доставки и всем её дочерним локациям (наследование)
     */
    protected function getRegionFromRequest(Request $request): ?ShippingLocation
    {
        $shippingLocationId = $request->input('shipping_location_id');
        $legacyRegionId = $request->input('region_id');
        $locationId = $shippingLocationId ?? $legacyRegionId;

        if (!$locationId) {
            $request->attributes->set('warehouse_destination', app(\App\Services\Shipping\CatalogDestination::class)->resolve($request, null));
            $request->merge(['_region' => null, '_region_id' => null]);
            return null;
        }

        Log::debug('Resolving product location from request', [
            'shipping_location_id' => $shippingLocationId,
            'region_id' => $legacyRegionId,
            'resolved_location_id' => $locationId,
            'source' => $shippingLocationId ? 'shipping_location_id' : 'region_id',
            'path' => $request->path(),
        ]);

        if ($shippingLocationId === null && $legacyRegionId !== null) {
            Log::info('Using legacy region_id for product location resolution', [
                'region_id' => $legacyRegionId,
                'path' => $request->path(),
            ]);
        }

        // Ищем локацию доставки (может быть любого типа: федеральный округ, регион, город)
        $location = ShippingLocation::where('id', $locationId)
            ->where('is_active', true)
            ->first();

        if (!$location) {
            Log::warning('Invalid or inactive location provided for product request', [
                'resolved_location_id' => $locationId,
                'shipping_location_id' => $shippingLocationId,
                'region_id' => $legacyRegionId,
                'path' => $request->path(),
            ]);
            throw \Illuminate\Validation\ValidationException::withMessages(['shipping_location_id' => 'Локация не найдена или отключена.']);
        }

        $request->attributes->set('warehouse_destination', app(\App\Services\Shipping\CatalogDestination::class)->resolve($request, $location));
        return $location;
    }

    /**
     * Запрос «горячий» (первая страница без фильтров) — дольше кэшируем и прогреваем.
     */
    protected function isHotIndexRequest(Request $request): bool
    {
        if ($request->input('page', 1) != 1) {
            return false;
        }
        $perPage = (int) $request->get('per_page', 20);
        if ($perPage < 1 || $perPage > 20) {
            return false;
        }
        if ($request->filled('category_id') || $request->filled('category_slug')) {
            return false;
        }
        if ($request->filled('room_slug') || $request->filled('room_id')) {
            return false;
        }
        if ($request->filled('search') || $request->filled('price_min') || $request->filled('price_max')) {
            return false;
        }
        if ($request->filled('region_id') || $request->filled('shipping_location_id')) {
            return false;
        }
        $colors = $request->input('colors', []);
        $sizes = $request->input('sizes', []);
        if (!empty($colors) || !empty($sizes) || !empty($request->input('element_colors'))) {
            return false;
        }
        if ($request->filled('manufacturer_id') || $request->filled('manufacturer_slug')) {
            return false;
        }
        $attrs = $this->parseAttributesFromRequest($request);
        return empty($attrs);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/count",
     *     operationId="countProducts",
     *     summary="Количество товаров по фильтрам каталога",
     *     tags={"Products"},
     *     @OA\Response(response=200, description="Количество уникальных карточек",
     *         @OA\JsonContent(type="object", @OA\Property(property="total", type="integer")))
     * )
     * Full parameter contract is maintained in public/api-docs/openapi.json.
     */
    public function count(Request $request): JsonResponse
    {
        return $this->index($request, countOnly: true);
    }

    /** Filter facets are independent from the paginated product-card response. */
    public function filters(Request $request): JsonResponse
    {
        return $this->index($request, filtersOnly: true);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products",
     *     operationId="getProducts",
     *     summary="Получить список товаров",
     *     description="Возвращает список товаров с пагинацией, фильтрацией и сортировкой",
     *     tags={"Products"},
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="Номер страницы",
     *         required=false,
     *         @OA\Schema(type="integer", example=1)
     *     ),
     *     @OA\Parameter(
     *         name="per_page",
     *         in="query",
     *         description="Количество товаров на странице (максимум 100)",
     *         required=false,
     *         @OA\Schema(type="integer", example=20)
     *     ),
     *     @OA\Parameter(
     *         name="category_id",
     *         in="query",
     *         description="ID категории",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="category_slug",
     *         in="query",
     *         description="Slug категории",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="price_min",
     *         in="query",
     *         description="Минимальная цена",
     *         required=false,
     *         @OA\Schema(type="number", format="float")
     *     ),
     *     @OA\Parameter(
     *         name="price_max",
     *         in="query",
     *         description="Максимальная цена",
     *         required=false,
     *         @OA\Schema(type="number", format="float")
     *     ),
     *     @OA\Parameter(
     *         name="search",
     *         in="query",
     *         description="Поисковый запрос",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="region_id",
     *         in="query",
     *         description="ID региона доставки",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="sort_by",
     *         in="query",
     *         description="Поле для сортировки (created_at, price, name, units_sold, rating)",
     *         required=false,
     *         @OA\Schema(type="string", example="created_at")
     *     ),
     *     @OA\Parameter(
     *         name="sort_order",
     *         in="query",
     *         description="Направление сортировки (asc, desc)",
     *         required=false,
     *         @OA\Schema(type="string", example="desc")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Список товаров",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object")),
     *             @OA\Property(property="links", type="object"),
     *             @OA\Property(property="meta", type="object")
     *         )
     *     )
     * )
     */
    public function index(Request $request, bool $countOnly = false, bool $filtersOnly = false): AnonymousResourceCollection|JsonResponse
    {
        $stageStarted = hrtime(true);
        $request->attributes->set('catalog_timing', []);
        $request->attributes->remove('catalog_serialization_start_ns');
        if (is_string($request->input('include_filters'))) {
            $includeFiltersInput = strtolower(trim($request->input('include_filters')));
            if (in_array($includeFiltersInput, ['true', 'false'], true)) {
                $request->merge(['include_filters' => $includeFiltersInput === 'true']);
            }
        }

        $request->validate([
            'on_sale' => 'sometimes|boolean',
            'include_filters' => 'sometimes|boolean',
            'price_min' => 'sometimes|numeric|min:0|max:100000000000',
            'price_max' => 'sometimes|numeric|min:0|max:100000000000',
            'sort_by' => 'sometimes|in:created_at,price,name,units_sold,rating,distance',
            'sort_order' => 'sometimes|in:asc,desc',
        ]);
        $dimensionRules = [];
        foreach (\App\Services\Product\CatalogFilterService::DIMENSIONS as $dimension => $slug) {
            $dimensionRules[$dimension.'_min'] = ['sometimes', 'numeric', 'min:0', 'max:1000000'];
            $dimensionRules[$dimension.'_max'] = ['sometimes', 'numeric', 'min:0', 'max:1000000'];
            if ($request->has($dimension.'_min') && $request->has($dimension.'_max')) {
                $dimensionRules[$dimension.'_max'][] = 'gte:'.$dimension.'_min';
            }
        }
        $request->validate($dimensionRules);
        $includeFilters = $request->boolean('include_filters', true);
        $categorySlugs = $request->input('category_slugs', []);
        if (is_string($categorySlugs)) {
            $categorySlugs = explode(',', $categorySlugs);
        }
        validator(['category_slugs' => $categorySlugs], [
            'category_slugs' => 'array|max:100', 'category_slugs.*' => 'string|max:255',
        ])->validate();
        $categorySlugs = array_values(array_unique(array_filter(array_map('trim', $categorySlugs))));
        sort($categorySlugs);
        // Комната (вторая таксономия): сводим к продуктовым категориям + базовый фильтр из комнаты.
        $roomSlug = $request->get('room_slug') ?? $request->get('room_id');
        $roomRevisionId = null;
        $roomCategoryIds = null;
        $roomEffectiveFilters = null;
        if ($roomSlug) {
            $room = Room::where('slug', $roomSlug)->orWhere('id', $roomSlug)->first();
            if ($room) {
                $roomRevisionId = (int) $room->id;
                // Ограничения комнаты (с наследованием) применим ниже — сузив ими фильтр пользователя.
                $roomEffectiveFilters = $room->effectiveFilters();
                // productCategories самой комнаты И всех подкомнат (родитель = товары подкомнат).
                $roomIds = Room::getAllDescendantIdsFor($room->id);
                $rooms = Room::whereIn('id', $roomIds)->with('productCategories')->get();
                $ids = [];
                foreach ($rooms as $r) {
                    foreach ($r->productCategories as $cat) {
                        $ids = array_merge($ids, Category::getAllDescendantIdsFor($cat->id));
                    }
                }
                $roomCategoryIds = array_values(array_unique($ids));
            } else {
                $roomCategoryIds = []; // комната не найдена — пустой список
            }
        }

        // Создаем детальный ключ кэша с учетом всех параметров запроса
        $perPage = max(1, min((int) $request->get('per_page', 20), 100));
        $page = max(1, (int) $request->input('page', 1));
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        $categoryId = $request->get('category_id');
        $categorySlug = $request->get('category_slug');
        $priceMin = $request->get('price_min');
        $priceMax = $request->get('price_max');
        $search = $request->get('search');
        $colors = $request->input('colors', []);
        $sizes = $request->input('sizes', []);
        $attributes = $this->parseAttributesFromRequest($request);
        $manufacturerId = $request->get('manufacturer_id');
        $manufacturerSlug = $request->get('manufacturer_slug');
        // Нормализуем массивы для ключа кэша. Пустые фильтры = не применяем, показываем все товары.
        if (is_string($colors)) {
            $colors = array_filter(array_map('trim', explode(',', $colors)));
        }
        if (is_string($sizes)) {
            $sizes = array_filter(array_map('trim', explode(',', $sizes)));
        }
        if (!is_array($colors)) {
            $colors = [];
        }
        if (!is_array($sizes)) {
            $sizes = [];
        }
        // Пустые значения и null — считаем «фильтр не задан»
        $colors = array_values(array_filter(array_map('trim', $colors)));
        $sizes = array_values(array_filter(array_map('trim', $sizes)));

        $elementColors = $request->input('element_colors', []);
        $catalogInput = ['price_min' => $priceMin, 'price_max' => $priceMax,
            'colors' => $colors, 'element_colors' => is_array($elementColors) ? $elementColors : [],
            'sizes' => $sizes, 'attributes' => $attributes,
            'attribute_search' => is_array($request->input('attribute_search')) ? $request->input('attribute_search') : [],
            'on_sale' => $request->boolean('on_sale')];
        foreach (\App\Services\Product\CatalogFilterService::DIMENSIONS as $dimension => $slug) {
            foreach (['min', 'max'] as $bound) {
                $catalogInput[$dimension.'_'.$bound] = $request->input($dimension.'_'.$bound);
            }
        }

        // Visibility can change the result set: include location and all new filters in the cache key.
        $cacheKeyPayload = sprintf(
            'index:page:%d:per_page:%d:sort_by:%s:sort_order:%s:category_id:%s:category_slug:%s:price_min:%s:price_max:%s:search:%s:colors:%s:sizes:%s:attributes:%s:manufacturer:%s',
            $page,
            $perPage,
            $sortBy ?: 'null',
            $sortOrder,
            $categoryId ?: 'null',
            $categorySlug ?: 'null',
            $priceMin ?: 'null',
            $priceMax ?: 'null',
            $search ?: 'null',
            implode(',', $colors),
            implode(',', $sizes),
            json_encode($attributes),
            $manufacturerId ?: $manufacturerSlug ?: 'null'
        );
        $revisionCategoryIds = array_map('intval', $roomCategoryIds ?? []);
        if ($categoryId) {
            $revisionCategoryIds = array_merge($revisionCategoryIds, Category::getAllDescendantIdsFor((int) $categoryId));
        }
        if ($categorySlug) {
            $resolvedCategoryId = Category::where('slug', $categorySlug)->value('id');
            if ($resolvedCategoryId) {
                $revisionCategoryIds = array_merge($revisionCategoryIds, Category::getAllDescendantIdsFor((int) $resolvedCategoryId));
            }
        }
        if ($categorySlugs !== []) {
            foreach (Category::whereIn('slug', $categorySlugs)->pluck('id') as $resolvedCategoryId) {
                $revisionCategoryIds = array_merge($revisionCategoryIds, Category::getAllDescendantIdsFor((int) $resolvedCategoryId));
            }
        }
        $revisionCategoryIds = array_values(array_unique(array_map('intval', $revisionCategoryIds)));
        sort($revisionCategoryIds);
        $catalogRevision = $this->catalogRevisionForScope($revisionCategoryIds, filled($search), $roomRevisionId);
        $ratingRevision = $sortBy === 'rating'
            ? Cache::get('catalog_rating_revision:all', '0')
            : 'not-applicable';
        $cacheKey = 'idx:v3:' . md5($cacheKeyPayload . '|rating_revision:'.$ratingRevision.'|room:' . ($roomSlug ?: 'null')
            .'|room_constraints:'.json_encode([$roomEffectiveFilters, $roomCategoryIds])
            .'|dimension_filters:'.json_encode($catalogInput).'|categories:'.json_encode($categorySlugs).'|sale:'.(int) $request->boolean('on_sale')
            .'|revision:'.$catalogRevision
            .'|location:'.($request->input('shipping_location_id') ?? $request->input('region_id') ?? 'none'));

        // ВАЖНО: Получаем регион из запроса ДО построения запроса
        // Передаём объект в request, чтобы ProductResource не вызывал find() на каждый товар (N+1)
        $location = $this->getRegionFromRequest($request);
        $destination = app(\App\Services\Shipping\CatalogDestination::class)->resolve($request, $location);
        $request->attributes->set('warehouse_destination', $destination);
        $regionalWarehouseIds = (! $countOnly && ! $filtersOnly)
            ? app(RegionalAvailability::class)->warehouses($destination)->modelKeys()
            : [];
        $fulfillmentRevision = $this->fulfillmentRevisionForWarehouses($regionalWarehouseIds);
        $cacheKey = ($sortBy === 'rating' ? 'idx:sku-rating-page-v5:' : 'idx:sku-page-v4:').sha1($cacheKey.json_encode($destination).$fulfillmentRevision.app(\App\Services\Pricing\PricingEngine::class)->cacheContext($location));
        if ($location) {
            $request->merge(['_region_id' => $location->id, '_region' => $location]);
            if (! $countOnly) {
                $this->regionRuleService->preloadRulesForLocation($location);
            }
        }

        $stageStarted = $this->catalogTiming($request, 'catalog_context', $stageStarted);

        $query = Product::query()->catalogItems()->soldSeparately()->with(['taxons', 'manufacturer', 'manufacturerAttributes.values', 'variantManufacturerAttributes.values', 'parentProduct.manufacturerAttributes.values']);
        $categoryResolved = null;
        if ($categoryId) {
            $query->inCategory($categoryId);
            $categoryResolved = Category::find($categoryId);
        }

        if ($categorySlug) {
            $categoryResolved = Category::where('slug', $categorySlug)->first();
            if ($categoryResolved) {
                $query->inCategory($categoryResolved->id);
            } else {
                // Категория не найдена — не отдаём все товары, а пустой список
                $query->whereRaw('1 = 0');
            }
        }

        if ($categorySlugs) {
            $categories = Category::whereIn('slug', $categorySlugs)->get();
            if ($categories->count() !== count($categorySlugs)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['category_slugs' => 'Одна из выбранных категорий не найдена.']);
            }
            $ids = $categories->flatMap(fn ($category) => Category::getAllDescendantIdsFor($category->id))->unique()->values()->all();
            $query->where(fn ($scope) => $scope->whereHas('taxons', fn ($taxons) => $taxons->whereIn('taxons.id', $ids))
                ->orWhereHas('parentProduct.taxons', fn ($taxons) => $taxons->whereIn('taxons.id', $ids)));
        }

        // Товары комнаты = объединение товаров её продуктовых категорий (с потомками).
        if ($roomCategoryIds !== null) {
            if (! empty($roomCategoryIds)) {
                $query->where(fn ($scope) => $scope->whereHas('taxons', fn ($q) => $q->whereIn('taxons.id', $roomCategoryIds))
                    ->orWhereHas('parentProduct.taxons', fn ($q) => $q->whereIn('taxons.id', $roomCategoryIds)));
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($search) {
            $query->search($search);
        }

        // Фильтр по производителю
        if ($manufacturerId) {
            $query->where(fn ($scope) => $scope->where('manufacturer_id', (int) $manufacturerId)
                ->orWhere(fn ($inherited) => $inherited->whereNull('manufacturer_id')
                    ->whereHas('parentProduct', fn ($parent) => $parent->where('manufacturer_id', (int) $manufacturerId))));
        } else if ($manufacturerSlug) {
            $query->where(fn ($scope) => $scope->whereHas('manufacturer', fn ($maker) => $maker->where('slug', $manufacturerSlug))
                ->orWhere(fn ($inherited) => $inherited->whereNull('manufacturer_id')
                    ->whereHas('parentProduct.manufacturer', fn ($maker) => $maker->where('slug', $manufacturerSlug))));
        }

        $baseQueryForFilters = clone $query;
        $catalogFilters = app(\App\Services\Product\CatalogFilterService::class)->forLocation($location);
        $catalogFilters->apply($query, $catalogFilters->filters($catalogInput, $roomEffectiveFilters ?? []));
        $countCacheKey = $this->catalogCountCacheKey($query, $request, $location, $catalogRevision);
        if ($countOnly) {
            $total = Cache::remember($countCacheKey, 60, fn () => (clone $query)->reorder()->count('products.id'));

            return response()->json(['total' => $total]);
        }

        $categoryId = $categoryResolved?->id ?? $categoryId;
        if ($filtersOnly) {
            $filtersStarted = hrtime(true);
            $filtersCacheMiss = false;

            $filters = $categoryId && (clone $baseQueryForFilters)->limit(1)->exists() === false
                ? $this->emptyCatalogFiltersMeta()
                : ($this->resolveCatalogFiltersMeta(
                    $request,
                    $catalogFilters,
                    $baseQueryForFilters,
                    $catalogInput,
                    $roomEffectiveFilters ?? [],
                    $location,
                    $categoryId,
                    $categorySlugs,
                    $roomSlug,
                    $catalogRevision,
                    $filtersCacheMiss,
                ) ?? $this->emptyCatalogFiltersMeta());

            $stageStarted = $this->catalogTiming(
                $request,
                $filtersCacheMiss ? 'catalog_filters_miss' : 'catalog_filters_hit_or_skipped',
                $filtersStarted,
            );
            $request->attributes->set('catalog_serialization_start_ns', $stageStarted);

            return response()->json(['filters' => $filters]);
        }

        if ($sortBy !== 'distance') {
            app(RegionalAvailability::class)->orderFirst($query, $regionalWarehouseIds);
        }
        if ($sortBy === 'distance') {
            if (! $destination['specified']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['directory_external_id' => 'Для сортировки по расстоянию выберите местоположение.']);
            }
            app(\App\Services\Inventory\CatalogWarehouseDistance::class)->order($query,
                $catalogFilters->skus($baseQueryForFilters, $catalogFilters->filters($catalogInput, $roomEffectiveFilters ?? [])), $destination);
        } elseif ($sortBy === 'price') {
            $prices = $catalogFilters->skus($baseQueryForFilters, $catalogFilters->filters($catalogInput, $roomEffectiveFilters ?? []))
                ->selectRaw('products.id AS root_id, catalog_prices.effective_price AS effective_price');
            $query->leftJoinSub($prices, 'root_prices', 'root_prices.root_id', '=', 'products.id')
                ->select('products.*')->orderByRaw('root_prices.effective_price IS NULL')->orderBy('root_prices.effective_price', $sortOrder)->orderBy('products.id');
        } elseif ($sortBy !== 'rating') {
            $this->applyCatalogSort($query, $sortBy, $sortOrder);
        }

        $stageStarted = $this->catalogTiming($request, 'catalog_query', $stageStarted);
        $indexTtl = $this->isHotIndexRequest($request) ? (int) config('cache_segments.hot_ttl', 86400) : (int) config('cache_segments.cold_ttl', 36000);

        $emptyFiltersResponse = function () use ($request, $perPage, $page, $includeFilters) {
            $location = $this->getRegionFromRequest($request);
            if ($location) {
                $request->merge(['_region_id' => $location->id, '_region' => $location]);
            }
            $request->merge(['_list_view' => true]);
            $emptyPaginator = new LengthAwarePaginator([], 0, $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);
            return ProductResource::collection($emptyPaginator)->additional([
                'meta' => ['filters' => $includeFilters ? $this->emptyCatalogFiltersMeta() : null, 'fulfillment' => ['delivery_quote_endpoint' => '/api/v1/shipping/quote', 'delivery_days_source' => 'warehouse_fulfillment']],
            ]);
        };

        // Пустая категория: по кэшу или один exists() — сразу отдаём пустой список без загрузки карточек и построения фасетов
        if ($categoryId) {
            $emptyCategoryKey = 'empty_category:v3:'.sha1($this->canonicalCatalogSql($baseQueryForFilters).json_encode($baseQueryForFilters->getBindings()).$catalogRevision);
            if (Cache::get($emptyCategoryKey)) {
                return $emptyFiltersResponse();
            }
            if ((clone $baseQueryForFilters)->limit(1)->exists() === false) {
                Cache::put($emptyCategoryKey, true, 300); // 5 мин; сбрасывается при сохранении товара/категории
                return $emptyFiltersResponse();
            }
        }

        $pageCacheMiss = false;
        $tags = $revisionCategoryIds !== []
            ? array_map(fn (int $id): string => "category_{$id}_products", $revisionCategoryIds)
            : ['product_index_cache'];
        // Keep the contextual ordering, membership and SQL-derived values separate
        // from the region-independent product models and their relations.
        $pageData = $this->catalogCacheFill(function () use ($tags, $cacheKey, $query, $perPage, $page, &$pageCacheMiss, $indexTtl, $countCacheKey, $sortBy, $sortOrder) {
            return Product::cachedWithTags(
                $tags,
                $cacheKey,
                function () use ($query, $perPage, $page, &$pageCacheMiss, $countCacheKey, $sortBy, $sortOrder) {
                    $pageCacheMiss = true;
                    // Build exact rating order only on cache miss.
                    $total = null;
                    if ($sortBy === 'rating') {
                        // Membership/count never depends on rating. Do not
                        // execute the joins or regional sorting for COUNT(*).
                        $total = Cache::remember($countCacheKey, 60, fn () => (clone $query)->reorder()->count('products.id'));
                        if ($total === 0 || ($page - 1) * $perPage >= $total) {
                            return ['total' => $total, 'rows' => []];
                        }
                        $query = clone $query;
                        $this->applyCatalogSort($query, $sortBy, $sortOrder);
                        // Only the ordered IDs are cached. Sorting full product
                        // descriptions/BLOBs forces needless disk filesorts.
                        $query->select('products.id');
                    }
                    return $this->fetchProductsForCache($query, $perPage, $page, $countCacheKey, $total);
                },
                $indexTtl,
                singleFlight: true
            );
        });

        $stageStarted = $this->catalogTiming($request, $pageCacheMiss ? 'catalog_page_miss' : 'catalog_page_hit', $stageStarted);
        $cardsCacheMiss = false;
        $products = $this->hydrateCatalogPage($pageData, $perPage, $page, $cardsCacheMiss);
        $stageStarted = $this->catalogTiming($request, $cardsCacheMiss ? 'catalog_cards_miss' : 'catalog_cards_hit_or_empty', $stageStarted);

        // Передаём локацию в request для ProductResource (избегаем N+1)
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id, '_region' => $location]);
        }

        // Фасеты не блокируют получение карточек при include_filters=false.
        $filtersMeta = null;
        $filtersCacheMiss = false;
        if ($includeFilters) {
            $filtersMeta = $this->resolveCatalogFiltersMeta(
                $request,
                $catalogFilters,
                $baseQueryForFilters,
                $catalogInput,
                $roomEffectiveFilters ?? [],
                $location,
                $categoryId,
                $categorySlugs,
                $roomSlug,
                $catalogRevision,
                $filtersCacheMiss,
            );
        }

        $stageStarted = $this->catalogTiming($request, $filtersCacheMiss ? 'catalog_filters_miss' : 'catalog_filters_hit_or_skipped', $stageStarted);

        if ($location) {
            $this->regionRuleService->preloadRulesForLocation($location);
        }

        // Облегчённый ответ для списка: без specifications и seo — меньше payload и быстрее сериализация
        $request->merge(['_list_view' => true]);
        $this->markAvailableInRegion($request, $products->pluck('id')->all(), $regionalWarehouseIds);
        $request->attributes->set('matching_sku_ids', $catalogFilters->skus((clone $baseQueryForFilters)->whereIn('products.id', $products->pluck('id')),
            $catalogFilters->filters($catalogInput, $roomEffectiveFilters ?? []))->pluck('products.id')->all());
        app(\App\Services\Pricing\PricingEngine::class)->preload($request->attributes->get('matching_sku_ids'), $location);

        $stageStarted = $this->catalogTiming($request, 'catalog_availability_pricing', $stageStarted);
        $request->attributes->set('catalog_serialization_start_ns', $stageStarted);
        $request->attributes->set('include_catalog_card_gallery', true);
        $this->preloadCatalogReviewCounts($request, $products->getCollection());

        return ProductResource::collection($products)->additional([
            'meta' => [
                'filters' => $filtersMeta,
                'fulfillment' => ['delivery_quote_endpoint' => '/api/v1/shipping/quote', 'delivery_days_source' => 'warehouse_fulfillment'],
            ],
        ]);
    }

    private function catalogRevisionForScope(array $categoryIds, bool $search, ?int $roomId): string
    {
        $revisions = [];
        if ($categoryIds === []) {
            $revisions['all'] = Cache::get('catalog_filters_revision:all', '0');
            if ($search) {
                $revisions['search'] = Cache::get('catalog_search_revision:all', '0');
            }
        } else {
            foreach ($categoryIds as $categoryId) {
                $revisions['category:'.$categoryId] = Cache::get('catalog_filters_revision:category:'.$categoryId, '0');
            }
        }
        if ($roomId !== null) {
            $revisions['room:'.$roomId] = Cache::get('catalog_filters_revision:room:'.$roomId, '0');
        }

        return sha1(json_encode($revisions));
    }

    private function fulfillmentRevisionForWarehouses(array $warehouseIds): string
    {
        $warehouseIds = array_values(array_unique(array_map('intval', $warehouseIds)));
        sort($warehouseIds);
        if ($warehouseIds === []) {
            return (string) Cache::get('fulfillment_revision:all', '0');
        }
        $revisions = [];
        foreach ($warehouseIds as $warehouseId) {
            $revisions[$warehouseId] = Cache::get('fulfillment_warehouse_revision:'.$warehouseId, '0');
        }

        return sha1(json_encode($revisions));
    }

    private function catalogRelatedProductIds(array $productIds): array
    {
        $parentIds = Product::query()->whereIn('id', $productIds)
            ->whereNotNull('parent_product_id')->pluck('parent_product_id')
            ->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_unique(array_merge(array_map('intval', $productIds), $parentIds)));
        sort($ids);

        return $ids;
    }

    private function catalogPriceRevision(array $productIds): array
    {
        $revisions = [];
        foreach ($productIds as $id) {
            $revisions[$id] = Cache::get('catalog_price_revision:'.$id, '0');
        }

        return $revisions;
    }

    private function catalogCardRevision(array $productIds): array
    {
        $revisionProductIds = $this->catalogRelatedProductIds($productIds);
        $productRevisions = [];
        foreach ($revisionProductIds as $id) {
            $productRevisions[$id] = Cache::get('catalog_product_revision:'.$id, '0');
        }

        $taxonIds = DB::table('model_taxons')
            ->where('model_type', (new Product)->getMorphClass())
            ->whereIn('model_id', $revisionProductIds)
            ->pluck('taxon_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $categoryRevisions = [];
        foreach ($taxonIds as $taxonId) {
            $categoryRevisions[$taxonId] = Cache::get('catalog_filters_revision:category:'.$taxonId, '0');
        }

        return ['products' => $productRevisions, 'categories' => $categoryRevisions];
    }

    /**
     * Eloquent assigns process-wide sequential aliases to self-referencing
     * subqueries. Map them by first occurrence before hashing SQL so console
     * warm-up and each HTTP request produce identical keys.
     */
    private function canonicalCatalogSql(\Illuminate\Database\Eloquent\Builder $query): string
    {
        $aliases = [];

        return preg_replace_callback('/\blaravel_reserved_\d+\b/', function (array $match) use (&$aliases): string {
            return $aliases[$match[0]] ??= 'laravel_reserved_'.count($aliases);
        }, $query->toSql());
    }

    /** Stable count cache: independent of page and sort, but scoped to all membership/price context. */
    private function catalogCountCacheKey(\Illuminate\Database\Eloquent\Builder $query, Request $request, ?ShippingLocation $location, string $catalogRevision): string
    {
        $countQuery = (clone $query)->reorder();
        $destination = $request->attributes->get('warehouse_destination');

        return 'catalog_count:v1:'.sha1(
            $this->canonicalCatalogSql($countQuery)
            .json_encode($countQuery->getBindings())
            .$catalogRevision
            .json_encode($destination)
            .app(\App\Services\Pricing\PricingEngine::class)->cacheContext($location)
        );
    }

    /** Build facets through the same query context as products/count. */
    private function resolveCatalogFiltersMeta(
        Request $request,
        \App\Services\Product\CatalogFilterService $catalogFilters,
        \Illuminate\Database\Eloquent\Builder $baseQueryForFilters,
        array $catalogInput,
        array $roomEffectiveFilters,
        ?ShippingLocation $location,
        mixed $categoryId,
        array $categorySlugs,
        ?string $roomSlug,
        string $catalogRevision,
        ?bool &$cacheMiss = null,
    ): ?array {
        if (! ($categoryId || $categorySlugs || $roomSlug)) {
            return null;
        }

        $cacheKey = 'product_filters_meta:sku-v3:'.sha1(
            $this->canonicalCatalogSql($baseQueryForFilters)
            .json_encode([$baseQueryForFilters->getBindings(), $catalogInput, $roomEffectiveFilters, $location?->id])
            .$catalogRevision
            .app(\App\Services\Pricing\PricingEngine::class)->cacheContext($location)
        );

        return $this->catalogCacheFill(function () use (
            $cacheKey,
            $catalogFilters,
            $baseQueryForFilters,
            $catalogInput,
            $roomEffectiveFilters,
            &$cacheMiss,
        ): array {
            return app(CatalogFilterMetaCache::class)->remember($cacheKey, function () use (
                $catalogFilters,
                $baseQueryForFilters,
                $catalogInput,
                $roomEffectiveFilters,
                &$cacheMiss,
            ): array {
                if ($cacheMiss !== null) {
                    $cacheMiss = true;
                }

                return $catalogFilters->meta($baseQueryForFilters, $catalogInput, $roomEffectiveFilters);
            });
        });
    }

    /** Empty facet payload follows the same public shape as CatalogFilterService::meta(). */
    private function emptyCatalogFiltersMeta(): array
    {
        return [
            'price' => ['min' => 0, 'max' => 0],
            'colors' => [],
            'color_elements' => [],
            'sizes' => [],
            'attributes' => [],
            'manufacturers' => [],
            'has_on_sale' => false,
            'has_sale' => false,
            'facet_mode' => 'excluding_self',
            'dimensions' => array_fill_keys(['width', 'depth', 'height'], ['min' => null, 'max' => null, 'unit' => 'mm']),
        ];
    }

    /** Busy cache fills must not fall through to a second expensive query. */
    private function catalogCacheFill(callable $fill): mixed
    {
        try {
            return $fill();
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $error) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => 'Каталог временно занят. Повторите запрос.',
                'code' => 'catalog_cache_busy',
            ], 503)->header('Retry-After', '2')->header('Cache-Control', 'private, no-store'));
        }
    }

    /** Measure request-local catalog stages without exposing SQL or customer context. */
    private function catalogTiming(Request $request, string $stage, int $started): int
    {
        $now = hrtime(true);
        $timings = $request->attributes->get('catalog_timing', []);
        $timings[$stage] = round(($now - $started) / 1_000_000, 2);
        $request->attributes->set('catalog_timing', $timings);

        return $now;
    }

    private function applyCatalogSort(\Illuminate\Database\Eloquent\Builder $query, string $sortBy, string $sortOrder): void
    {
        if ($sortBy === 'rating') {
            try {
                app(\App\Services\Catalog\Transfer\UnifiedRatingSummary::class)->sort($query, $sortOrder);
            } catch (\Illuminate\Database\QueryException $error) {
                // No comparable full rating when the snapshot cannot be read.
                // Keep the existing regional priority and deterministic ID order.
                report($error);
            }
        } else {
            $query->orderBy($sortBy, $sortOrder);
        }
        $query->orderBy('products.id', 'asc');
    }

    /** Cache only the ordered SKU IDs, pagination total and query-specific projections. */
    protected function fetchProductsForCache(\Illuminate\Database\Eloquent\Builder $query, int $perPage, int $page, string $countCacheKey, ?int $total = null): array
    {
        $total ??= Cache::remember($countCacheKey, 60, fn () => (clone $query)->reorder()->count('products.id'));
        $rows = (clone $query)->setEagerLoads([])->forPage($page, $perPage)->get();

        return [
            'total' => $total,
            'rows' => $rows->map(fn (Product $product) => [
                'id' => $product->id,
                'projections' => array_intersect_key($product->getAttributes(), array_flip(['rating', 'nearest_distance_km'])),
            ])->all(),
        ];
    }

    /**
     * Reuse the same batch of catalog cards for identical SKU sets, regardless
     * of region, filters, order or customer. Never cache resolved prices,
     * availability, request-specific palettes or response resources here.
     */
    private function hydrateCatalogPage(array $pageData, int $perPage, int $page, bool &$cacheMiss): LengthAwarePaginator
    {
        $ids = array_values(array_unique(array_map('intval', array_column($pageData['rows'], 'id'))));
        sort($ids, SORT_NUMERIC);
        $cards = collect();
        if ($ids !== []) {
            // Static card payloads do not contain regional stock or current prices.
            $key = 'idx:sku-cards-v2:'.sha1(json_encode([$ids, $this->catalogCardRevision($ids)]));
            $cards = $this->catalogCacheFill(function () use ($key, $ids, &$cacheMiss) {
                return Product::cachedWithTags([], $key, function () use ($ids, &$cacheMiss) {
                    $cacheMiss = true;

                    return Product::query()->catalogItems()->soldSeparately()->whereKey($ids)->with([
                        'taxons',
                        'manufacturer',
                        'manufacturerAttributes.values',
                        'variantManufacturerAttributes.values',
                        'parentProduct.manufacturerAttributes.values',
                        'parentProduct.media',
                        'parentProduct.taxons',
                        'parentProduct.manufacturer',
                        'media',
                    ])->get()->keyBy('id');
                }, 300, singleFlight: true);
            });
        }

        $priceProductIds = $this->catalogRelatedProductIds($ids);
        $priceRevision = $this->catalogPriceRevision($priceProductIds);
        $priceKey = 'idx:sku-prices-v1:'.sha1(json_encode([$priceProductIds, $priceRevision]));
        $prices = Cache::remember($priceKey, 300, function () use ($priceProductIds): array {
            return Product::query()->whereKey($priceProductIds)->get(['id', 'price', 'original_price'])
                ->mapWithKeys(fn (Product $product): array => [(int) $product->id => [
                    'price' => (float) $product->price,
                    'original_price' => $product->original_price !== null ? (float) $product->original_price : null,
                ]])->all();
        });
        $stockRows = $ids !== []
            ? Product::query()->select(['id', 'stock'])->whereKey($ids)->with('warehouseStocks.warehouse')->get()->keyBy('id')
            : collect();

        $items = collect($pageData['rows'])->map(function (array $row) use ($cards, $prices, $stockRows) {
            $card = $cards->get($row['id']);
            if ($card === null) {
                return null;
            }
            $product = clone $card;
            $product->setRawAttributes(array_replace($product->getAttributes(), $row['projections']), true);
            $price = $prices[(int) $row['id']] ?? null;
            if ($price !== null) {
                $product->setAttribute('price', $price['price']);
                $product->setAttribute('original_price', $price['original_price']);
            }
            if ($product->relationLoaded('parentProduct') && $product->parentProduct) {
                $parent = clone $product->parentProduct;
                $parentPrice = $prices[(int) $parent->id] ?? null;
                if ($parentPrice !== null) {
                    $parent->setAttribute('price', $parentPrice['price']);
                    $parent->setAttribute('original_price', $parentPrice['original_price']);
                }
                $product->setRelation('parentProduct', $parent);
            }
            $stockProduct = $stockRows->get((int) $row['id']);
            if ($stockProduct) {
                $product->setAttribute('stock', $stockProduct->stock);
            }
            $product->setRelation(
                'warehouseStocks',
                $stockProduct?->warehouseStocks ?? new \Illuminate\Database\Eloquent\Collection(),
            );

            return $product;
        })->filter()->values();

        return new LengthAwarePaginator($items, $pageData['total'], $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/{slug}",
     *     operationId="getProductDetails",
     *     summary="Получить детальную информацию о товаре",
     *     description="Возвращает товар с вариациями, характеристиками, блоками фич и доставки.
     *         При передаче color_options[<группа>] и size для вариативного товара пытается вернуть конкретную вариацию.",
     *     tags={"Products"},
     *     @OA\Parameter(
     *         name="slug",
     *         in="path",
     *         description="Slug или ID товара",
     *         required=true,
     *         @OA\Schema(type="string", example="divan-uglovoi-modul-s-iashhikom")
     *     ),
     *     @OA\Parameter(
     *         name="color_options",
     *         in="query",
     *         description="Выбор вариации по цвету: color_options[<key группы из color_options>]=<key варианта>, например color_options[main]=belyi&color_options[fasad]=dub-votan-belyi",
     *         required=false,
     *         style="deepObject",
     *         @OA\Schema(type="object", additionalProperties=@OA\Schema(type="string"))
     *     ),
     *     @OA\Parameter(
     *         name="size",
     *         in="query",
     *         description="Коммерческий размер вариации: значение или slug характеристики size (не физические габариты товара)",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="region_id",
     *         in="query",
     *         description="ID региона доставки для применения региональных правил цен и наличия",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(name="include_related", in="query", description="0 — не вычислять и не возвращать похожие товары", @OA\Schema(type="boolean", default=true)),
     *     @OA\Parameter(name="include_bundle", in="query", description="0 — не вычислять редакционную подборку; продаваемые комплекты по-прежнему описаны в product", @OA\Schema(type="boolean", default=true)),
     *     @OA\Response(
     *         response=200,
     *         description="Детальная информация о товаре",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="product", type="object"),
     *             @OA\Property(
     *                 property="variant_info",
     *                 type="object",
     *                 nullable=true,
     *                 description="Доступные размеры для цвета и цвета для размера у вариативных товаров"
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Товар не найден или недоступен в регионе"
     *     )
     * )
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        // Получаем регион из запроса
        $region = $this->getRegionFromRequest($request);

        // ВАЖНО: Устанавливаем _region_id в request ДО загрузки продукта,
        // чтобы ProductDetailResource мог получить регион для применения правил
        if ($region) {
            $request->merge(['_region_id' => $region->id]);
            $this->regionRuleService->preloadRulesForLocation($region);
        }

        // Параметры вариации:
        // - attributes[size]=slug
        // - attr_size=...
        // - size=... (legacy / simple)
        // Цвет — отдельно: color_options[<группа>]=<вариант>.
        $attributesParam = $request->get('attributes', []);
        if (!is_array($attributesParam)) {
            $attributesParam = [];
        }
        $attributesParam = array_filter($attributesParam);

        // Если attributes[] не передали — соберем из остальных поддерживаемых форматов.
        if ($attributesParam === []) {
            $attributesParam = $this->parseAttributesFromRequest($request);

            $size = trim((string) $request->query('size', ''));
            if ($size !== '') {
                $attributesParam['size'] = [$size];
            }
        }

        $colorOptions = ProductVariantSelector::colorSelection($request->get('color_options'));

        $cacheKey = "show_sku_v2_{$slug}" . (empty($attributesParam) ? '' : '_' . json_encode($attributesParam))
            . ($colorOptions === [] ? '' : '_colors_' . json_encode($colorOptions)) . ($region ? "_region_{$region->id}" : '');
        $productId = $this->resolveProductShowCacheId($slug);
        $loadProductCallback = function () use ($slug, $attributesParam, $colorOptions) {
            return $this->loadProductForShow($slug, $attributesParam, $colorOptions);
        };
        $supportsTags = in_array(config('cache.default'), ['redis', 'memcached'], true);
        if ($productId !== null && $supportsTags) {
            $product = \Illuminate\Support\Facades\Cache::tags(['product_show_' . $productId])->remember(
                Product::cacheKey($cacheKey),
                36000,
                $loadProductCallback
            );
        } else {
            $product = $loadProductCallback();
        }

        if ($region) {
            $variant = $product->isVariant() ? $product : null;
            $parentProduct = $product->isVariant() ? $product->parentProduct : $product;
            if (!$this->regionRuleService->isVisibleInRegion($parentProduct, $region, $variant)) {
                return response()->json([
                    'message' => 'Товар недоступен в выбранном регионе',
                ], 404);
            }
        }

        $request->merge(['_list_view' => true]);
        // Omitted flags preserve the original response for existing consumers.
        $includeBundle = $request->boolean('include_bundle', true);
        $includeRelated = $request->boolean('include_related', true);
        $payload = ['product' => new ProductDetailResource($product), 'variant_info' => null];

        if ($includeBundle || $includeRelated) {
            $parentForLists = $this->resolveParentProductForLists($product);
            if ($includeBundle) {
                $payload['bundle'] = [
                    'data' => ProductResource::collection($this->fetchBundleProducts($parentForLists))->resolve($request),
                ];
            }
            if ($includeRelated) {
                $payload['related'] = [
                    'data' => ProductResource::collection($this->fetchRelatedProducts($parentForLists))->resolve($request),
                ];
            }
        }

        return response()->json($payload);
    }

    /** AI-01: read-only catalogue image candidates for the exact selected SKU. */
    public function visualizationReference(int $id, \App\Services\Product\CatalogVisualizationReference $references): JsonResponse
    {
        return response()->json($references->resolve($id))->header('Cache-Control', 'no-store');
    }

    /**
     * ID родителя для тегированного кэша карточки (родитель или parent вариации по slug).
     */
    protected function resolveProductShowCacheId(string $slug): ?int
    {
        $parentId = Product::query()
            ->where('slug', $slug)
            ->whereNull('parent_product_id')
            ->value('id');

        if ($parentId !== null) {
            return (int) $parentId;
        }

        if (\is_numeric($slug)) {
            $numericId = (int) $slug;
            $exists = Product::query()
                ->where('id', $numericId)
                ->whereNull('parent_product_id')
                ->exists();

            return $exists ? $numericId : Product::whereKey($numericId)->value('parent_product_id');
        }

        $variantParentId = Product::query()
            ->where('slug', $slug)
            ->whereNotNull('parent_product_id')
            ->value('parent_product_id');

        return $variantParentId !== null ? (int) $variantParentId : null;
    }

    /** A deliberately selected external subset; never included in the native review resource. */
    public function ozonSelectedReviews(Request $request, int $id): JsonResponse
    {
        $kind = $request->validate(['kind' => 'sometimes|in:text,rating_only'])['kind'] ?? 'text';
        $product = Product::catalogItems()->soldSeparately()->findOrFail($id);
        $parent = $product->isVariant() ? $product->parentProduct : $product;
        abort_unless($parent, 404);
        $region = $this->getRegionFromRequest($request);
        if ($region) {
            $this->regionRuleService->preloadRulesForLocation($region);
            abort_unless($this->regionRuleService->isVisibleInRegion($parent, $region, $product->isVariant() ? $product : null), 404);
        }

        $selection = app(\App\Services\Catalog\Transfer\OzonSelectedReviewRead::class)->forOffer($product);
        $counts = (clone $selection)->selectRaw('COUNT(*) AS total, SUM(CASE WHEN has_text = 1 THEN 1 ELSE 0 END) AS text_count')->first();
        $total = (int) $counts->total;
        $textCount = (int) $counts->text_count;
        $rows = $selection->where('has_text', $kind === 'text')->orderByDesc('source_published_at')->orderByDesc('id')
            ->paginate(20, ['id', 'source_published_at', 'rating', 'comment']);

        return response()->json(['data' => $rows->items(), 'total' => $total, 'text_count' => $textCount,
            'rating_only_count' => $total - $textCount, 'last_page' => $rows->lastPage()])
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * Загрузить карточку: родитель по slug, вариация по attributes или прямой URL вариации (/product/{variant-slug}).
     */
    protected function loadProductForShow(string $slug, array $attributesParam, array $colorOptions = []): Product
    {
        $parentEagerLoad = [
            'taxons',
            'taxons.parent',
            'variants' => function ($query) {
                $query->active()->with(['attributes']);
            },
        ];

        $product = Product::query()
            ->where(function ($query) use ($slug) {
                $query->where('slug', $slug)
                    ->orWhere('id', $slug);
            })
            ->whereNull('parent_product_id')
            ->with($parentEagerLoad)
            ->active()
            ->soldSeparately()
            ->first();

        if ($product !== null) {
            if ($product->isVariable() && ($attributesParam !== [] || $colorOptions !== [])) {
                $variationSelection = [];
                foreach ($attributesParam as $attributeSlug => $rawValue) {
                    $candidates = is_array($rawValue) ? $rawValue : [$rawValue];
                    foreach ($candidates as $candidate) {
                        $candidate = trim((string) $candidate);
                        if ($candidate !== '') {
                            $variationSelection[$attributeSlug] = $candidate;
                            break;
                        }
                    }
                }

                $variant = $this->variantSelector->variant($product, $variationSelection, $colorOptions);
                if ($variant) {
                    return $this->loadVariantForShow($variant);
                }
            }

            return $product;
        }

        $variant = Product::query()
            ->where(function ($query) use ($slug): void {
                $query->where('slug', $slug);
                if (ctype_digit($slug)) {
                    $query->orWhere('id', (int) $slug);
                }
            })
            ->whereNotNull('parent_product_id')
            ->active()
            ->soldSeparately()
            ->first();

        if ($variant === null) {
            abort(404, 'Товар не найден');
        }

        return $this->loadVariantForShow($variant);
    }

    protected function loadVariantForShow(Product $variant): Product
    {
        $loadedVariant = $variant->load([
            'taxons',
            'taxons.parent',
            'variantAttributeValues.attribute',
            'parentProduct' => function ($query) {
                $query->active()->with([
                    'taxons',
                    'taxons.parent',
                    'variants' => function ($vQuery) {
                        $vQuery->active()->with(['attributes']);
                    },
                ]);
            },
        ]);

        if (! $loadedVariant->parentProduct || ! $this->productHasActiveState($loadedVariant->parentProduct)) {
            abort(404, 'Товар не найден');
        }

        return $loadedVariant;
    }

    protected function productHasActiveState(Product $product): bool
    {
        $state = $product->state;

        if ($state instanceof \UnitEnum) {
            return $state->value() === Product::ACTIVE;
        }

        return (string) $state === Product::ACTIVE;
    }

    protected function resolveParentProductForLists(Product $product): Product
    {
        if (!$product->isVariant()) {
            return $product;
        }

        if (!$product->relationLoaded('parentProduct')) {
            $product->load([
                'parentProduct' => fn ($query) => $query->active(),
            ]);
        }

        return $product->parentProduct ?? $product;
    }

    /**
     * @return array<string, mixed>
     */
    protected function bundleListEagerLoad(): array
    {
        return [
            'taxons',
            'variants' => fn ($q) => $q->active()->orderBy('id'),
            'media',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function relatedListEagerLoad(): array
    {
        return [
            'taxons',
            'variants' => fn ($q) => $q->active()->orderBy('id'),
            'variants.media',
            'attributeValues.attribute',
            'manufacturer',
            'media',
        ];
    }

    protected function fetchBundleProducts(Product $parentProduct): \Illuminate\Support\Collection
    {
        $id = (int) $parentProduct->id;
        $hotTtl = (int) config('cache_segments.hot_ttl', 86400);
        $eager = $this->bundleListEagerLoad();

        return Product::cached("bundle_{$id}", function () use ($parentProduct, $eager) {
            return $parentProduct->bundleProducts()
                ->whereNull('parent_product_id')
                ->active()
                ->soldSeparately()
                ->with($eager)
                ->get();
        }, $hotTtl);
    }

    protected function fetchRelatedProducts(Product $parentProduct): \Illuminate\Support\Collection
    {
        $id = (int) $parentProduct->id;
        // Both the public API and the established admin "Related products"
        // section must resolve the SAME effective recommendations.
        $revision = (string) Cache::get('catalog_product_revision:'.$id, '0');
        return Product::cached("related_v5_{$id}_{$revision}", function () use ($parentProduct) {
            return app(\App\Services\Product\RelatedProductsResolver::class)
                ->forProduct($parentProduct, $this->relatedListEagerLoad())
                ->pluck('product')->values();
        });
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/featured",
     *     operationId="getFeaturedProducts",
     *     summary="Получить популярные товары",
     *     description="Возвращает до 12 товаров, отсортированных по количеству продаж (units_sold).",
     *     tags={"Products"},
     *     @OA\Response(
     *         response=200,
     *         description="Список популярных товаров",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     )
     * )
     */
    public function featured(Request $request): AnonymousResourceCollection|JsonResponse
    {
        // ВАЖНО: Получаем регион из запроса для применения правил корзины
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id]);
        }

        $products = $this->resolveHomeBlockProducts('featured', function () {
            return Product::with([
                'taxons',
                'variants' => fn ($q) => $q->active()->orderBy('id'),
                'attributeValues.attribute',
                'manufacturer',
                'media',
            ])
                ->catalogItems()
                ->soldSeparately()
                ->featured()
                ->limit(12)
                ->get();
        });

        return $this->collectionCards($request, $products);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/new",
     *     operationId="getNewProducts",
     *     summary="Получить новые товары",
     *     description="Возвращает до 12 новых товаров. Если существует активная подборка с slug=new, используются товары из неё, иначе — товары по дате создания.",
     *     tags={"Products"},
     *     @OA\Response(
     *         response=200,
     *         description="Список новых товаров",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     )
     * )
     */
    public function new(Request $request): AnonymousResourceCollection|JsonResponse
    {
        // ВАЖНО: Получаем регион из запроса для применения правил корзины
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id]);
        }

        $products = $this->resolveHomeBlockProducts('new', function () {
            return Product::with([
                'taxons',
                'variants' => fn ($q) => $q->active()->orderBy('id'),
                'attributeValues.attribute',
                'manufacturer',
                'media',
            ])
                ->catalogItems()
                ->soldSeparately()
                ->new()
                ->limit(12)
                ->get();
        });

        return $this->collectionCards($request, $products);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/sale",
     *     operationId="getSaleProducts",
     *     summary="Получить товары со скидками",
     *     description="Возвращает до 12 товаров, у которых цена меньше original_price.
     *         Если существует активная подборка с slug=sale, используются товары из неё.",
     *     tags={"Products"},
     *     @OA\Response(
     *         response=200,
     *         description="Список товаров со скидкой",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     )
     * )
     */
    public function sale(Request $request): AnonymousResourceCollection|JsonResponse
    {
        // ВАЖНО: Получаем регион из запроса для применения правил корзины
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id]);
        }

        $products = $this->resolveHomeBlockProducts('sale', function () use ($location) {
            $roots = Product::with([
                'taxons',
                'variants' => fn ($q) => $q->active()->orderBy('id'),
                'attributeValues.attribute',
                'manufacturer',
                'media',
            ])
                ->catalogItems()
                ->soldSeparately();
            app(\App\Services\Product\CatalogFilterService::class)->forLocation($location)->apply($roots, ['on_sale' => true]);
            return $roots->limit(12)->get();
        });

        return $this->collectionCards($request, $products);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/collections/{slug}",
     *     operationId="getProductCollection",
     *     summary="Получить товары из подборки",
     *     description="Возвращает товары из указанной подборки по её slug.",
     *     tags={"Products"},
     *     @OA\Parameter(
     *         name="slug",
     *         in="path",
     *         description="Slug подборки товаров",
     *         required=true,
     *         @OA\Schema(type="string", example="new")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Товары в подборке",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Подборка не найдена"
     *     )
     * )
     */
    public function collection(Request $request, string $slug): AnonymousResourceCollection|JsonResponse
    {
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id]);
            $this->regionRuleService->preloadRulesForLocation($location);
        }

        $collection = ProductCollection::where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if (!$collection) {
            return response()->json([
                'message' => 'Подборка не найдена',
            ], 404);
        }

        $hotTtl = (int) config('cache_segments.hot_ttl', 86400);
        $products = Product::cached('collection_sku_v1_' . $slug, function () use ($collection) {
            return $collection->getProductsForApi();
        }, $hotTtl);

        return $this->collectionCards($request, $products)->additional([
            'collection' => [
                'slug' => $collection->slug,
                'name' => $collection->name,
            ],
        ]);
    }

    private function collectionCards(Request $request, Collection $products): AnonymousResourceCollection
    {
        $request->attributes->set('include_catalog_card_gallery', true);
        if ($products->isNotEmpty()) {
            $products->loadMissing('parentProduct.media');
        }

        $ranked = $this->rankByRegion($request, $products);
        $this->preloadCatalogReviewCounts($request, $ranked);

        return ProductResource::collection($ranked);
    }

    /** Only the exact cards in this response; no facet/count/global work, no
     * cached product mutation, and no per-card review lookup. Collections
     * can be configured larger than one catalogue page, so bound each batch.
     * A failed batch is unknown, never a false zero. */
    private function preloadCatalogReviewCounts(Request $request, Collection $products): void
    {
        $counts = [];
        $ids = $products->filter(fn (Product $product): bool => ! $product->isVariable() || $product->isVariant())
            ->pluck('id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        foreach (array_chunk($ids, 100) as $batch) {
            try {
                $counts = array_replace($counts, app(\App\Services\Catalog\Transfer\OzonSelectedReviewRead::class)
                    ->countsForOffers($batch));
            } catch (\Illuminate\Database\QueryException $error) {
                report($error);
            }
        }
        $request->attributes->set('catalog_selected_review_counts', $counts);
        try {
            $request->attributes->set('catalog_unified_ratings', app(\App\Services\Catalog\Transfer\UnifiedRatingSummary::class)->forOffers($ids, $counts));
        } catch (\Illuminate\Database\QueryException $error) {
            report($error);
            $request->attributes->set('catalog_unified_ratings', []);
        }
    }

    private function rankByRegion(Request $request, Collection $products): Collection
    {
        $warehouseIds = app(RegionalAvailability::class)->warehouses($request->attributes->get('warehouse_destination'))->modelKeys();

        return app(RegionalAvailability::class)->putFirst($products, $this->markAvailableInRegion($request, $products->pluck('id')->all(), $warehouseIds) ?? []);
    }

    /** @return array<int, int>|null id доступных в регионе; null — пункт не передан */
    private function markAvailableInRegion(Request $request, array $productIds, array $warehouseIds): ?array
    {
        $available = $request->attributes->get('warehouse_destination')['specified']
            ? app(RegionalAvailability::class)->availableIds($productIds, $warehouseIds) : null;
        $request->attributes->set('available_in_region_ids', $available);

        return $available;
    }

    /**
     * Блоки главной: активная подборка по slug или fallback-скоуп, с кэшем и инвалидацией из админки.
     *
     * @return \Illuminate\Support\Collection<int, Product>
     */
    private function resolveHomeBlockProducts(string $slug, callable $scopeFallback): \Illuminate\Support\Collection
    {
        $hotTtl = (int) config('cache_segments.hot_ttl', 86400);
        $collection = ProductCollection::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->first();

        if ($collection) {
            return Product::cached('home_collection_sku_v1_' . $slug, function () use ($collection) {
                return $collection->getProductsForApi();
            }, $hotTtl);
        }

        return Product::cached('sku_v1_'.$slug, $scopeFallback, $hotTtl);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/{id}/related",
     *     operationId="getRelatedProducts",
     *     summary="Получить сопутствующие товары",
     *     description="Возвращает до 4 сопутствующих товаров для указанного товара.
     *         Приоритет: 1) явно привязанные сопутствующие товары,
     *         2) товары из тех же категорий, 3) fallback — первые активные товары каталога.",
     *     tags={"Products"},
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         description="ID товара",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Список сопутствующих товаров",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Товар не найден"
     *     )
     * )
     */
    /**
     * @OA\Get(
     *     path="/api/v1/products/{id}/bundle",
     *     operationId="getProductBundle",
     *     summary="Товары набора / комплекта",
     *     description="Возвращает товары, привязанные к карточке как «Входит в набор / комплект» (без лимита, порядок sort_order).",
     *     tags={"Products"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Список товаров набора"),
     *     @OA\Response(response=404, description="Товар не найден")
     * )
     */
    public function bundle(Request $request, int $id): AnonymousResourceCollection|JsonResponse
    {
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id]);
            $this->regionRuleService->preloadRulesForLocation($location);
        }

        $product = Product::with('parentProduct')->active()->findOrFail($id);
        $product = $this->resolveParentProductForLists($product);
        abort_unless($this->productHasActiveState($product), 404);

        $request->merge(['_list_view' => true]);

        $items = $this->fetchBundleProducts($product);

        \Illuminate\Support\Facades\Log::debug('[ProductController.bundle]', [
            'product_id' => $id,
            'count' => $items->count(),
            'region_id' => $request->get('_region_id'),
        ]);

        if ($items->isEmpty()) {
            \Illuminate\Support\Facades\Log::info('[ProductController.bundle] empty bundle', ['product_id' => $id]);
        }

        return ProductResource::collection($items);
    }

    public function related(Request $request, int $id): AnonymousResourceCollection|JsonResponse
    {
        $location = $this->getRegionFromRequest($request);
        if ($location) {
            $request->merge(['_region_id' => $location->id]);
            $this->regionRuleService->preloadRulesForLocation($location);
        }

        $product = Product::with('parentProduct')->active()->findOrFail($id);
        $product = $this->resolveParentProductForLists($product);
        abort_unless($this->productHasActiveState($product), 404);

        $request->merge(['_list_view' => true]);

        $related = $this->fetchRelatedProducts($product);

        return ProductResource::collection($related);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/products/search",
     *     operationId="searchProducts",
     *     summary="Поиск товаров",
     *     description="Полнотекстовый поиск по товарам с пагинацией и сортировкой.",
     *     tags={"Products"},
     *     @OA\Parameter(
     *         name="q",
     *         in="query",
     *         description="Поисковый запрос (минимум 2 символа)",
     *         required=true,
     *         @OA\Schema(type="string", example="диван")
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="Номер страницы",
     *         required=false,
     *         @OA\Schema(type="integer", example=1)
     *     ),
     *     @OA\Parameter(
     *         name="per_page",
     *         in="query",
     *         description="Количество товаров на странице",
     *         required=false,
     *         @OA\Schema(type="integer", example=20)
     *     ),
     *     @OA\Parameter(
     *         name="sort_by",
     *         in="query",
     *         description="Поле для сортировки (created_at, price, name, units_sold, rating)",
     *         required=false,
     *         @OA\Schema(type="string", example="created_at")
     *     ),
     *     @OA\Parameter(
     *         name="sort_order",
     *         in="query",
     *         description="Направление сортировки (asc, desc)",
     *         required=false,
     *         @OA\Schema(type="string", example="desc")
     *     ),
     *     @OA\Parameter(
     *         name="region_id",
     *         in="query",
     *         description="ID региона доставки для применения региональных правил",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Результаты поиска товаров",
     *         @OA\JsonContent(
     *             type="object",
     *             @OA\Property(property="data", type="array", @OA\Items(type="object"))
     *         )
     *     ),
     *     @OA\Response(
     *         response=422,
     *         description="Ошибка валидации (например, слишком короткий запрос)"
     *     )
     * )
     */
    public function search(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $request->validate([
            'q' => 'required|string|min:2',
            'sort_by' => 'sometimes|in:created_at,price,name,units_sold,rating,distance',
            'sort_order' => 'sometimes|in:asc,desc',
        ]);
        $original = $request->input('q');
        $request->merge(['search' => $original]);
        $result = $this->index($request);
        if (! $result instanceof AnonymousResourceCollection
            || ! $result->resource instanceof LengthAwarePaginator
            || $result->resource->total() !== 0) {
            return $result;
        }

        $correction = app(\App\Services\Product\CatalogSearchCorrection::class);
        foreach ($correction->candidates($original) as $group) {
            $matches = [];
            foreach ($group as $candidate) {
                $request->merge(['search' => $candidate]);
                if ($this->index($request, countOnly: true)->getData()->total > 0) {
                    $matches[] = $candidate;
                }
                if (count($matches) === 3) {
                    break;
                }
            }

            if (count($matches) > 1) {
                $request->merge(['search' => $original]);

                return $result->additional(array_replace_recursive($result->additional, [
                    'meta' => ['suggestions' => $matches],
                ]));
            }

            if ($matches !== []) {
                $request->merge(['search' => $matches[0]]);
                $corrected = $this->index($request);

                if ($corrected instanceof AnonymousResourceCollection && $corrected->resource->total() > 0) {
                    return $corrected->additional(array_replace_recursive($corrected->additional, [
                        'meta' => ['corrected_query' => $matches[0]],
                    ]));
                }
                break;
            }
        }

        $request->merge(['search' => $original]);

        return $result;
    }

    /**
     * Собрать attributes из запроса: поддержка attributes[slug][]=val1&attributes[slug][]=val2 и attr_slug=val1,val2.
     * Пустой результат = фильтр не задан, показываем все товары.
     *
     * @return array<string, array<int, string>>
     */
    private function parseAttributesFromRequest(Request $request): array
    {
        $attributes = $request->input('attributes', []);
        if (is_string($attributes)) {
            $attributes = json_decode($attributes, true) ?: [];
        }
        if (!is_array($attributes)) {
            $attributes = [];
        }

        if ($request->filled('manufacturers')) {
            $attributes[\App\Models\Product\Attribute::SLUG_MANUFACTURER] = is_array($request->input('manufacturers'))
                ? $request->input('manufacturers') : explode(',', $request->input('manufacturers'));
        }
        $allParams = $request->all();
        foreach ($allParams as $key => $value) {
            if (strpos($key, 'attr_') === 0 && strlen($key) > 5) {
                $attrSlug = substr($key, 5);
                $vals = is_array($value) ? $value : explode(',', (string) $value);
                $attributes[$attrSlug] = array_values(array_filter(array_map('trim', $vals)));
            }
            if (strpos($key, 'attributes[') === 0 && preg_match('/^attributes\[([^\]]+)\]/', $key, $matches)) {
                $attrSlug = $matches[1];
                if (!isset($attributes[$attrSlug])) {
                    $attributes[$attrSlug] = [];
                }
                $add = is_array($value) ? $value : [$value];
                foreach ($add as $v) {
                    $v = is_string($v) ? trim($v) : '';
                    if ($v !== '') {
                        $attributes[$attrSlug][] = $v;
                    }
                }
            }
        }

        $out = [];
        foreach ($attributes as $slug => $vals) {
            $vals = is_array($vals) ? $vals : [$vals];
            $vals = array_values(array_filter(array_map('trim', $vals)));
            if (count($vals) > 0) {
                $out[$slug] = $vals;
            }
        }
        return $out;
    }

}
