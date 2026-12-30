<?php

namespace App\Models\Traits;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Универсальный трейт для кэширования
 *
 * Особенности:
 * - Автоматическое использование тегов кэша (если поддерживается)
 * - Точечная инвалидация только связанных кэшей
 * - Опциональная асинхронная инвалидация
 * - Все работает "из коробки" без дополнительной настройки
 */
trait Cacheable
{
    protected array $cacheInvalidationCategoryIds = [];
    protected array $cacheInvalidationChangedFields = [];
    protected bool $cacheInvalidationWasDeleted = false;
    protected static int $cacheInvalidationBatchDepth = 0;
    protected static array $cacheInvalidationBatchModels = [];

    protected static function bootCacheable()
    {
        static::saving(function ($model): void {
            if (method_exists($model, 'taxons')) {
                $model->cacheInvalidationCategoryIds = array_values(array_unique(array_merge(
                    $model->cacheInvalidationCategoryIds,
                    $model->getCategoryIds(),
                )));
            }
        });
        static::deleting(function ($model): void {
            if (method_exists($model, 'taxons')) {
                $model->cacheInvalidationCategoryIds = array_values(array_unique(array_merge(
                    $model->cacheInvalidationCategoryIds,
                    $model->getCategoryIds(),
                )));
                $model->cacheInvalidationWasDeleted = true;
            }
        });
        static::saved(fn ($model) => $model->flushCache());
        static::deleted(fn ($model) => $model->flushCache());
    }

    /** Defer product invalidation during imports and flush shared category revisions once. */
    public static function beginCacheInvalidationBatch(): void
    {
        static::$cacheInvalidationBatchDepth++;
    }

    public static function endCacheInvalidationBatch(): void
    {
        if (static::$cacheInvalidationBatchDepth === 0) {
            return;
        }
        static::$cacheInvalidationBatchDepth--;
        if (static::$cacheInvalidationBatchDepth > 0) {
            return;
        }

        $models = array_values(static::$cacheInvalidationBatchModels);
        static::$cacheInvalidationBatchModels = [];
        if ($models === []) {
            return;
        }

        $categoryIds = [];
        foreach ($models as $model) {
            $model->performCacheFlush($categoryIds);
            $model->cacheInvalidationCategoryIds = [];
            $model->cacheInvalidationChangedFields = [];
            $model->cacheInvalidationWasDeleted = false;
        }
        foreach (array_values(array_unique(array_map('intval', $categoryIds))) as $categoryId) {
            $models[0]->flushCategoryIndexCache($categoryId);
        }
    }

    /**
     * Получить ключ кэша
     */
    public static function cacheKey(string $suffix = 'index'): string
    {
        return strtolower(class_basename(static::class)) . '_' . $suffix;
    }

    /**
     * Получить теги кэша для модели
     */
    public static function getCacheTags(): array
    {
        $modelName = strtolower(class_basename(static::class));
        return ["{$modelName}_cache", "global_cache"];
    }

    /**
     * Кэшировать данные
     * Автоматически использует теги, если драйвер поддерживает
     */
    public static function cached(string $suffix = 'index', ?callable $callback = null, int $ttl = 36000)
    {
        $key = static::cacheKey($suffix);

        // Автоматически используем теги, если поддерживается
        if (static::supportsCacheTags()) {
            $tags = static::getCacheTags();
            return Cache::tags($tags)->remember($key, $ttl, $callback ?? fn() => static::all());
        }

        // Fallback для драйверов без поддержки тегов
        return Cache::remember($key, $ttl, $callback ?? fn() => static::all());
    }

    /**
     * Кэшировать с дополнительными тегами (например, для категории)
     */
    public static function cachedWithTags(array $additionalTags, string $suffix = 'index', ?callable $callback = null, int $ttl = 36000, bool $singleFlight = false)
    {
        $key = static::cacheKey($suffix);
        $repository = static::supportsCacheTags()
            ? Cache::tags(array_merge(static::getCacheTags(), $additionalTags))
            : Cache::store();
        $callback ??= fn () => static::all();

        return $singleFlight
            ? static::rememberSingleFlight($repository, $key, $ttl, $callback)
            : $repository->remember($key, $ttl, $callback);
    }

    /**
     * Opt-in cache fill protection. Lock the logical key on the same store;
     * the tagged repository still owns reads, writes and invalidation.
     */
    public static function rememberSingleFlight(Repository $repository, string $key, int $ttl, callable $callback, ?int $waitSeconds = null)
    {
        $value = $repository->get($key);
        if ($value !== null) {
            return $value;
        }

        $store = $repository->getStore();
        if (! $store instanceof LockProvider) {
            // Do not run expensive parallel fills on a store without locks.
            throw new LockTimeoutException('Cache store does not support atomic locks.');
        }

        $waitSeconds = max(0, min(10, $waitSeconds ?? (int) config('cache.catalog_fill.wait_seconds', 2)));
        $leaseSeconds = max(1, min(600, (int) config('cache.catalog_fill.lease_seconds', 120)));
        $pollMs = max(50, min(500, (int) config('cache.catalog_fill.poll_ms', 100)));
        $lock = $store->lock('catalog-fill:'.hash('sha256', $key), $leaseSeconds)
            ->betweenBlockedAttemptsSleepFor($pollMs);

        try {
            $lock->block($waitSeconds);
        } catch (LockTimeoutException $error) {
            // The producer may have finished at the wait deadline.
            $value = $repository->get($key);
            if ($value !== null) {
                return $value;
            }

            throw $error;
        }

        try {
            // Recheck after acquisition: another worker may have filled it.
            $value = $repository->get($key);
            if ($value !== null) {
                return $value;
            }

            $value = $callback();
            // An expired producer must not knowingly replace a newer result.
            // This is an ownership check, not an atomic fencing transaction.
            if (! $lock->isOwnedByCurrentProcess()) {
                $winner = $repository->get($key);
                if ($winner !== null) {
                    return $winner;
                }

                throw new LockTimeoutException('Catalog cache fill lease expired.');
            }
            $repository->put($key, $value, $ttl);

            return $value;
        } finally {
            $lock->release();
        }
    }

    /**
     * Проверить, поддерживает ли драйвер кэша теги
     */
    protected static function supportsCacheTags(): bool
    {
        $driver = config('cache.default');
        return in_array($driver, ['redis', 'memcached']);
    }

    /**
     * Сбросить кэш модели
     * Автоматически определяет оптимальный способ инвалидации
     */
    public function flushCache(): void
    {
        if (static::$cacheInvalidationBatchDepth > 0 && strtolower(class_basename(static::class)) === 'product') {
            $key = (string) $this->getKey();
            $queued = static::$cacheInvalidationBatchModels[$key] ?? null;
            if ($queued && $queued !== $this) {
                $this->cacheInvalidationCategoryIds = array_merge(
                    $queued->cacheInvalidationCategoryIds,
                    $this->cacheInvalidationCategoryIds,
                );
                $this->cacheInvalidationChangedFields = array_merge(
                    $queued->cacheInvalidationChangedFields,
                    $this->cacheInvalidationChangedFields,
                );
                $this->cacheInvalidationWasDeleted = $this->cacheInvalidationWasDeleted || $queued->cacheInvalidationWasDeleted;
            }
            $this->cacheInvalidationCategoryIds = array_values(array_unique(array_merge(
                $this->cacheInvalidationCategoryIds,
                $this->getCategoryIds(),
            )));
            $this->cacheInvalidationChangedFields = array_values(array_unique(array_merge(
                $this->cacheInvalidationChangedFields,
                array_diff(array_keys($this->getChanges()), ['updated_at']),
            )));
            static::$cacheInvalidationBatchModels[$key] = $this;

            return;
        }
        if (config('cache.async_invalidation', false)) {
            dispatch(function () {
                $this->performCacheFlush();
            })->afterResponse();
            return;
        }

        $this->performCacheFlush();
        $this->cacheInvalidationCategoryIds = [];
        $this->cacheInvalidationChangedFields = [];
        $this->cacheInvalidationWasDeleted = false;
    }

    protected function performCacheFlush(?array &$deferredCategoryIds = null): void
    {
        $modelName = strtolower(class_basename(static::class));

        // Сбрасываем прямые кэши модели
        $this->flushDirectCache();

        // Специфичная логика для разных моделей
        if ($modelName === 'product') {
            $this->flushProductCache($deferredCategoryIds);
        } elseif ($modelName === 'category') {
            $this->flushCategoryCache();
        } else {
            // Для остальных моделей сбрасываем базовые ключи
            $this->flushBasicCache();
        }
    }

    /**
     * Сбросить прямые кэши модели (show, related)
     */
    protected function flushDirectCache(): void
    {
        $id = $this->getKey();
        $keys = [
            static::cacheKey('show_' . $id),
            static::cacheKey("related_{$id}"),
            static::cacheKey("bundle_{$id}"),
        ];

        if (isset($this->slug)) {
            $keys[] = static::cacheKey('show_' . $this->slug);
        }
        if (method_exists($this, 'getSlug')) {
            $keys[] = static::cacheKey('show_' . $this->getSlug());
        }

        foreach (array_unique($keys) as $key) {
            Cache::forget($key);
            if (static::supportsCacheTags()) {
                try {
                    Cache::tags(static::getCacheTags())->forget($key);
                } catch (\Throwable) {
                    // Plain forget remains available for stores without tag support.
                }
            }
        }
    }

    /**
     * Сбросить базовые кэши (для моделей без специфичной логики)
     */
    protected function flushBasicCache(): void
    {
        Cache::forget(static::cacheKey('menu_tree_v1'));
        Cache::forget(static::cacheKey('index'));
        Cache::forget(static::cacheKey('tree'));
        Cache::forget(static::cacheKey('featured'));
        Cache::forget(static::cacheKey('new'));
        Cache::forget(static::cacheKey('sale'));

        // Если поддерживаются теги, сбрасываем через теги
        if (static::supportsCacheTags()) {
            try {
                Cache::tags(static::getCacheTags())->flush();
            } catch (\Exception $e) {
                // Fallback уже выполнен выше
            }
        }
    }

    /**
     * Оптимизированный сброс кэша для Product
     */
    protected function flushProductCache(?array &$deferredCategoryIds = null): void
    {
        $productId = (int) $this->getKey();
        if ($productId <= 0) {
            return;
        }

        $changedFields = $this->cacheInvalidationChangedFields !== []
            ? $this->cacheInvalidationChangedFields
            : array_values(array_diff(array_keys($this->getChanges()), ['updated_at']));
        $staticFields = [
            'name', 'slug', 'sku', 'description', 'excerpt', 'state', 'manufacturer_id',
            'parent_product_id', 'is_variable', 'is_sellable_bundle', 'sold_only_in_bundle', 'related_products_mode',
        ];
        $priceFields = ['price', 'original_price', 'bundle_price'];
        $stockFields = ['stock'];
        $catalogFields = [
            'name', 'price', 'original_price', 'state', 'backorder',
            'units_sold', 'manufacturer_id', 'parent_product_id', 'is_variable',
            'is_sellable_bundle', 'sold_only_in_bundle',
        ];
        $searchFields = ['name', 'description', 'sku', 'external_id', 'manufacturer_id'];

        if ($this->cacheInvalidationWasDeleted || $changedFields === []
            || array_intersect($changedFields, $staticFields) !== []) {
            Cache::forever('catalog_product_revision:'.$productId, (string) \Illuminate\Support\Str::uuid());
        }
        if (array_intersect($changedFields, $priceFields) !== []) {
            Cache::forever('catalog_price_revision:'.$productId, (string) \Illuminate\Support\Str::uuid());
        }
        if (array_intersect($changedFields, $stockFields) !== []) {
            Cache::forever('fulfillment_product_revision:'.$productId, (string) \Illuminate\Support\Str::uuid());
            Cache::forever('fulfillment_revision:all', (string) \Illuminate\Support\Str::uuid());
        }
        if ($this->cacheInvalidationWasDeleted || $this->getCategoryIds() === []
            || array_intersect($changedFields, $catalogFields) !== []) {
            Cache::forever('catalog_filters_revision:all', (string) \Illuminate\Support\Str::uuid());
        }
        if ($this->cacheInvalidationWasDeleted || array_intersect($changedFields, $searchFields) !== []) {
            Cache::forever('catalog_search_revision:all', (string) \Illuminate\Support\Str::uuid());
        }

        // A new or changed product can make an external article ambiguous
        // even in another category. Invalidate all rating-order memberships.
        if ($this->cacheInvalidationWasDeleted || $this->wasRecentlyCreated || $changedFields === []
            || array_intersect($changedFields, ['sku', 'external_id', 'state', 'parent_product_id', 'is_variable', 'sold_only_in_bundle']) !== []) {
            Cache::forever('catalog_rating_revision:all', (string) \Illuminate\Support\Str::uuid());
        }

        $this->flushProductShowCacheByPattern();
        if (static::supportsCacheTags()) {
            try {
                Cache::tags(['product_search_product_'.$productId])->flush();
            } catch (\Throwable $error) {
                Log::warning('Product search tag flush failed: '.$error->getMessage(), ['product_id' => $productId]);
            }
        }

        $categoryIds = array_values(array_unique(array_merge(
            $this->cacheInvalidationCategoryIds,
            $this->getCategoryIds(),
        )));
        $categoryRelevant = $this->cacheInvalidationWasDeleted
            || $changedFields === []
            || array_intersect(array_merge($staticFields, $priceFields), $changedFields) !== [];
        if ($categoryRelevant) {
            if ($deferredCategoryIds !== null) {
                $deferredCategoryIds = array_merge($deferredCategoryIds, $categoryIds);
            } else {
                foreach ($categoryIds as $categoryId) {
                    $this->flushCategoryIndexCache((int) $categoryId);
                }
            }
        }

        if ($this->isVariant() && isset($this->parent_product_id)) {
            $parent = static::find($this->parent_product_id);
            if ($parent) {
                if ($this->cacheInvalidationWasDeleted || $changedFields === []
                    || array_intersect($staticFields, $changedFields) !== []) {
                    Cache::forever('catalog_product_revision:'.(int) $parent->id, (string) \Illuminate\Support\Str::uuid());
                }
                if (array_intersect($changedFields, $priceFields) !== []) {
                    Cache::forever('catalog_price_revision:'.(int) $parent->id, (string) \Illuminate\Support\Str::uuid());
                }
                if (array_intersect($changedFields, $stockFields) !== []) {
                    Cache::forever('fulfillment_product_revision:'.(int) $parent->id, (string) \Illuminate\Support\Str::uuid());
                }
                $parent->flushDirectCache();
                $parent->flushProductShowCacheByPattern();
            }
        }
        if (! $this->isVariant()) {
            $this->flushVariantsCache();
        }

        $featuredFields = ['name', 'state', 'units_sold', 'is_variable', 'is_sellable_bundle'];
        if ($this->cacheInvalidationWasDeleted || array_intersect($featuredFields, $changedFields) !== []) {
            Cache::forget(static::cacheKey('featured'));
            Cache::forget(static::cacheKey('new'));
            Cache::forget(static::cacheKey('sale'));
        }
    }

    /**
     * Оптимизированный сброс кэша для Category
     */
    protected function flushCategoryCache(): void
    {
        $categoryId = (int) $this->getKey();
        $revisionType = strtolower(class_basename(static::class)) === 'room' ? 'room' : 'category';
        $affectedCategoryIds = method_exists($this, 'getAllDescendantIds')
            ? $this->getAllDescendantIds()
            : [$categoryId];
        foreach (array_unique(array_map('intval', $affectedCategoryIds)) as $affectedId) {
            Cache::forever('catalog_filters_revision:'.$revisionType.':'.$affectedId, (string) \Illuminate\Support\Str::uuid());
        }

        // Ключи show/tree/index кладутся через cached() с тегами модели: на redis они
        // живут в теговом пространстве, поэтому один plain-forget их не видит — гасим и там.
        $keys = [
            static::cacheKey('menu_tree_v1'),
            static::cacheKey('show_' . $categoryId),
            static::cacheKey('tree'),
            static::cacheKey('index'),
        ];
        if (isset($this->slug)) {
            $keys[] = static::cacheKey('show_' . $this->slug);
        }
        foreach ($keys as $key) {
            Cache::forget($key);
            if (static::supportsCacheTags()) {
                try {
                    Cache::tags(static::getCacheTags())->forget($key);
                } catch (\Throwable $e) {
                    // теговый форгет недоступен — plain-forget уже выполнен
                }
            }
        }

        foreach (array_unique(array_map('intval', $affectedCategoryIds)) as $affectedId) {
            Cache::forget('empty_category:'.$affectedId);
            if ($revisionType === 'category') {
                if (static::supportsCacheTags()) {
                    try {
                        Cache::tags(["category_{$affectedId}_products"])->flush();
                    } catch (\Throwable) {
                        $this->flushCategoryProductsCacheFallback();
                    }
                } else {
                    $this->flushCategoryProductsCacheFallback();
                }
            }
        }
    }

    /**
     * Получить ID категорий товара
     */
    protected function getCategoryIds(): array
    {
        if (! method_exists($this, 'taxons')) {
            return [];
        }

        $ids = $this->taxons()->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (method_exists($this, 'isVariant') && $this->isVariant() && $this->parent_product_id) {
            $parent = static::find($this->parent_product_id);
            if ($parent) {
                $ids = array_merge($ids, $parent->taxons()->pluck('id')->map(fn ($id) => (int) $id)->all());
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Сбросить кэш индекса категории
     */
    protected function flushCategoryIndexCache(int $categoryId): void
    {
        $categoryModel = \App\Models\Product\Category::class;
        Cache::forever('catalog_filters_revision:category:'.$categoryId, (string) \Illuminate\Support\Str::uuid());

        // Сбрасываем только кэш этой категории
        Cache::forget($categoryModel::cacheKey("show_{$categoryId}"));

        // Сбрасываем мета-данные фильтров категории (используются в API списка товаров)
        Cache::forget('product_filters_meta:cat:' . $categoryId);

        // Сбрасываем маркер «пустая категория» (при добавлении товара категория может стать непустой)
        Cache::forget('empty_category:' . $categoryId);

        // Сбрасываем кэши товаров этой категории через теги
        if (static::supportsCacheTags()) {
            try {
                Cache::tags(["category_{$categoryId}_products"])->flush();
            } catch (\Exception $e) {
                // Игнорируем ошибки
            }
        }
    }

    /**
     * Сбросить ВСЕ ключи кэша страницы товара (show_{slug}, show_{slug}_region_X и т.д.).
     * API кэширует ответ с тегом product_show_{id}; при сбросе по этому тегу удаляются все варианты ключа.
     * Без тегов Cache::forget() не удаляет ключи, сохранённые через Cache::tags()->remember().
     */
    protected function flushProductShowCacheByPattern(): void
    {
        $id = $this->getKey();
        $slug = $this->slug ?? (method_exists($this, 'getSlug') ? $this->getSlug() : null);
        if ($id === null && $slug === null) {
            return;
        }

        // При поддержке тегов API кэширует страницу товара с тегом product_show_{id} — сбрасываем по тегу
        if (static::supportsCacheTags()) {
            try {
                Cache::tags(['product_show_' . $id])->flush();
            } catch (\Throwable $e) {
                Log::warning('flushProductShowCacheByPattern (tags) failed: ' . $e->getMessage());
            }
        }

        // Точечный сброс (для драйверов без тегов и на случай кэша без тега)
        Cache::forget(static::cacheKey('show_' . $id));
        if ($slug !== null && $slug !== '') {
            Cache::forget(static::cacheKey('show_' . $slug));
        }
    }

    /**
     * Сбросить кэши вариаций
     */
    protected function flushVariantsCache(): void
    {
        if (method_exists($this, 'variants')) {
            $variants = $this->variants()->pluck('id');
            foreach ($variants as $variantId) {
                Cache::forget(static::cacheKey("show_{$variantId}"));
            }
        }
    }

    /**
     * Сбросить кэши категорий, в которых находится товар
     */
    protected function flushCategoryCaches(): void
    {
        $categoryModel = \App\Models\Product\Category::class;

        // Сбрасываем базовые кэши категорий
        Cache::forget($categoryModel::cacheKey('index'));
        Cache::forget($categoryModel::cacheKey('tree'));
    }

    /**
     * Fallback: сбросить кэши товаров категории (без тегов)
     */
    protected function flushCategoryProductsCacheFallback(): void
    {
        $productModel = \App\Models\Product\Product::class;
        Cache::forget($productModel::cacheKey('index'));
        Cache::forget($productModel::cacheKey('featured'));
        Cache::forget($productModel::cacheKey('new'));
        Cache::forget($productModel::cacheKey('sale'));
    }

    /**
     * Сбросить все кэши модели (для критических операций)
     */
    public function flushAllCache(): void
    {
        if (static::supportsCacheTags()) {
            try {
                Cache::tags(static::getCacheTags())->flush();
            } catch (\Exception $e) {
                $this->flushBasicCache();
            }
        } else {
            $this->flushBasicCache();
        }
    }
}
