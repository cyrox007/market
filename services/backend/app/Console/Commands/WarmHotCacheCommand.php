<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\RoomController;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use Illuminate\Console\Command;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

class WarmHotCacheCommand extends Command
{
    protected $signature = 'cache:warm-hot
                            {--dry-run : Не выполнять запросы, только показать список}';

    protected $description = 'Прогреть меню, популярные категории и блоки главной с параметрами витрины';

    public function handle(): int
    {
        try {
            $locations = $this->locations();
            $categories = $this->popularCategories();
        } catch (\Throwable $e) {
            $this->error('FAIL план прогрева: '.$e->getMessage());

            return self::FAILURE;
        }

        $operations = [
            ['/categories', CategoryController::class, 'index', []],
            ['/categories/tree', CategoryController::class, 'tree', ['view' => 'menu']],
            ['/rooms/tree', RoomController::class, 'tree', ['view' => 'menu']],
            ['/products/featured', ProductController::class, 'featured', []],
            ['/products/new', ProductController::class, 'new', []],
            ['/products/sale', ProductController::class, 'sale', []],
        ];

        // Контракт toApiParams и fetchCatalogPage на витрине (первая страница,
        // popular, без пользовательских фильтров). Фасеты не зависят от сортировки.
        foreach ($categories as $slug) {
            foreach ($locations as $location) {
                $scope = ['category_slug' => $slug] + $location;
                $operations[] = ['/products', ProductController::class, 'index', $scope + [
                    'sort_by' => 'units_sold',
                    'sort_order' => 'desc',
                    'per_page' => 12,
                    'page' => 1,
                    'include_filters' => 0,
                ]];
                $operations[] = ['/products/filters', ProductController::class, 'filters', $scope];
            }
        }

        $failed = 0;
        foreach ($operations as [$path, $controller, $method, $params]) {
            $uri = '/api/v1'.$path.($params ? '?'.http_build_query($params) : '');

            if ($this->option('dry-run')) {
                $this->line('PLANNED '.$uri);
                continue;
            }

            try {
                $this->warm($uri, $controller, $method);
                $this->line('OK '.$uri);
            } catch (\Throwable $e) {
                $failed++;
                $this->error('FAIL '.$uri.': '.$e->getMessage());
            }
        }

        $this->info(sprintf('Операций: %d, ошибок: %d%s', count($operations), $failed, $this->option('dry-run') ? ' (dry-run)' : ''));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Без города и максимум четыре явно настроенных контекста, как в запросах браузера. */
    private function locations(): array
    {
        $configured = config('cache_segments.warm_location_contexts', '[]');
        $configured = is_string($configured) ? json_decode($configured, true, flags: JSON_THROW_ON_ERROR) : $configured;
        if (! is_array($configured) || ! array_is_list($configured) || count($configured) > 4) {
            throw new \InvalidArgumentException('CACHE_WARM_LOCATION_CONTEXTS: ожидается JSON-массив максимум из 4 контекстов.');
        }

        $locations = [[]];
        foreach ($configured as $context) {
            if (! is_array($context) || array_diff(array_keys($context), ['region_id', 'directory_external_id'])) {
                throw new \InvalidArgumentException('Контекст прогрева допускает только region_id и directory_external_id.');
            }

            $location = [];
            if (array_key_exists('region_id', $context)) {
                $id = filter_var($context['region_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (! $id || ! ShippingLocation::whereKey($id)->where('is_active', true)->exists()) {
                    throw new \InvalidArgumentException('Контекст прогрева содержит неизвестный или неактивный region_id.');
                }
                $location['region_id'] = $id;
            }

            if (array_key_exists('directory_external_id', $context)) {
                $id = $context['directory_external_id'];
                if (! is_string($id) || trim($id) === '' || strlen($id) > 128) {
                    throw new \InvalidArgumentException('Некорректный directory_external_id в контексте прогрева.');
                }
                $location['directory_external_id'] = trim($id);
            }

            if (! in_array($location, $locations, true)) {
                $locations[] = $location;
            }
        }

        return $locations;
    }

    /**
     * Ранжируем активные категории по продажам доступных в каталоге SKU,
     * при равенстве — по числу SKU. Учитываем родительские категории и
     * принадлежность ТП к категориям родительского товара без двойного счёта.
     */
    private function popularCategories(): array
    {
        $limit = max(1, min(10, (int) config('cache_segments.warm_category_limit', 3)));
        $categories = Category::active()->get(['id', 'parent_id', 'slug', 'priority'])->keyBy('id');
        if ($categories->isEmpty()) {
            return [];
        }

        $items = Product::query()->catalogItems()->soldSeparately();
        $assigned = fn (string $column) => (clone $items)
            ->join('model_taxons as mt', 'mt.model_id', '=', $column)
            ->where('mt.model_type', (new Product)->getMorphClass())
            ->whereIn('mt.taxon_id', $categories->keys())
            ->select('products.id as product_id', 'products.units_sold', 'mt.taxon_id')
            ->toBase();

        $rows = DB::query()->fromSub(
            $assigned('products.id')->union($assigned('products.parent_product_id')),
            'assigned_skus',
        )->orderBy('product_id')->cursor();

        $totals = [];
        $lastProductId = null;
        $seen = [];
        foreach ($rows as $row) {
            if ($lastProductId !== $row->product_id) {
                $lastProductId = $row->product_id;
                $seen = [];
            }
            $category = $categories->get($row->taxon_id);
            while ($category && ! isset($seen[$category->id])) {
                $seen[$category->id] = true;
                $totals[$category->id]['sales'] = ($totals[$category->id]['sales'] ?? 0) + (int) $row->units_sold;
                $totals[$category->id]['count'] = ($totals[$category->id]['count'] ?? 0) + 1;
                $category = $categories->get($category->parent_id);
            }
        }

        return $categories->filter(fn ($category) => isset($totals[$category->id]) && filled($category->slug))
            ->sortBy(fn ($category) => [
                -$totals[$category->id]['sales'],
                -$totals[$category->id]['count'],
                $category->priority,
                $category->id,
            ])
            ->take($limit)->pluck('slug')->values()->all();
    }

    /**
     * Используем тот же контроллер и обычный GET Request, включая сериализацию
     * ресурса. Внутренний вызов не расходует HTTP-лимиты покупателей.
     */
    private function warm(string $uri, string $controller, string $method): void
    {
        $previousRequest = app('request');
        $request = Request::create(rtrim(config('app.url'), '/').$uri, 'GET', server: ['HTTP_ACCEPT' => 'application/json']);
        app()->instance('request', $request);
        Facade::clearResolvedInstance('request');

        try {
            $response = app($controller)->$method($request);
            if ($response instanceof Responsable) {
                $response = $response->toResponse($request);
            }
            if (! $response instanceof Response || ! $response->isSuccessful()) {
                throw new \RuntimeException('HTTP '.($response instanceof Response ? $response->getStatusCode() : 'invalid response'));
            }
        } finally {
            app()->instance('request', $previousRequest);
            Facade::clearResolvedInstance('request');
        }
    }
}
