<?php

namespace App\Services\Product;

use App\Models\Product\Attribute;
use App\Models\Product\Product;
use App\Models\Settings\ProductStockSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Снимок составной формы, а не блокировка на всё время редактирования. */
final class ProductAggregateVersion
{
    private const PARENT_FIELDS = ['id', 'parent_product_id', 'is_variable', 'is_sellable_bundle', 'state', 'name', 'sku', 'external_id', 'description', 'length', 'width', 'height', 'weight'];

    public function capture(Product $root, Product $offer, string $scope = 'offer'): string
    {
        return DB::transaction(function () use ($root, $offer, $scope): string {
            [$version, $freshRoot, $freshOffer] = $this->snapshot((int) $root->getKey(), (int) $offer->getKey(), [], $scope);
            $this->copy($root, $freshRoot);
            if ($root !== $offer) {
                $this->copy($offer, $freshOffer);
            }
            return $version;
        });
    }

    /** Возвращает хеши связанных разделов для последующего аудита в этой же транзакции. */
    public function assertCurrent(Product $root, Product $offer, string $expected, array $selectedSkuIds = [], string $scope = 'offer'): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Проверка версии требует транзакции.');
        }
        [$actual, $freshRoot, $freshOffer, $before] = $this->snapshot((int) $root->getKey(), (int) $offer->getKey(), $selectedSkuIds, $scope);
        if ($expected === '' || ! hash_equals($expected, $actual)) {
            throw new StaleProductAggregate('Карточка, предложение или зависимые данные изменились после открытия формы.');
        }
        $this->copy($root, $freshRoot);
        if ($root !== $offer) {
            $this->copy($offer, $freshOffer);
        }
        return $before;
    }

    public function changes(Product $root, Product $offer, array $before, string $scope = 'offer'): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Проверка изменений требует транзакции.');
        }
        [, , , $after] = $this->snapshot((int) $root->getKey(), (int) $offer->getKey(), [], $scope);
        $changed = [];
        foreach ($before as $field => $digest) {
            if (isset($after[$field]) && ! hash_equals($digest, $after[$field])) {
                $changed[] = $field;
            }
        }
        return $changed;
    }

    private function copy(Product $target, Product $source): void
    {
        $target->setRawAttributes($source->getRawOriginal(), true);
        $target->setRelations([]);
    }

    /** Блокируем и пустой диапазон pivot-записей при MySQL REPEATABLE READ. */
    private function rows(Builder $query, array $columns): array
    {
        foreach ($columns as $column) {
            if ($column === 'id' || str_ends_with($column, '_id') || $column === 'sort_order') {
                $query->orderBy($column);
            }
        }
        $rows = $query->lockForUpdate()->get($columns)->map(fn ($row) => (array) $row)->all();
        // SQL collation может считать строковые значения равными, PHP-сортировка канонизирует их.
        usort($rows, fn (array $a, array $b) => strcmp(serialize($a), serialize($b)));
        return $rows;
    }

    private function modelData(Product $product, array $fields): array
    {
        $data = Arr::only($product->getRawOriginal(), $fields);
        ksort($data);
        return $data;
    }

    private function ids(array $rows, string $field): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($row) => (int) ($row[$field] ?? 0), $rows))));
    }

    private function snapshot(int $rootId, int $offerId, array $selectedSkuIds, string $scope): array
    {
        // Единый порядок с оформлением заказа: сначала родитель, затем предложение.
        $root = Product::query()->lockForUpdate()->find($rootId);
        $offer = $rootId === $offerId ? $root : Product::query()->lockForUpdate()->find($offerId);
        if (! $root || ! $offer || $root->parent_product_id !== null
            || ($rootId !== $offerId && ((int) $offer->parent_product_id !== $rootId || ! $root->isVariable()))) {
            throw new StaleProductAggregate('Товар или торговое предложение больше не принадлежит этой карточке.');
        }

        $ids = array_values(array_unique([$rootId, $offerId]));
        $data = ['scope' => $scope];
        if ($scope === 'kit') {
            $data += $this->kitData($root, $offer, $selectedSkuIds);
        } else {
            // Цена родителя вычисляется из соседних ТП; не отклоняем независимое редактирование.
            $data['root'] = $this->modelData($root, self::PARENT_FIELDS);
            $offerFields = self::PARENT_FIELDS;
            if (! $root->is_sellable_bundle && $scope !== 'root') {
                array_push($offerFields, 'original_price', 'backorder');
                if ($scope !== 'offer-edit') {
                    array_push($offerFields, 'price', 'onec_price_locked');
                }
            }
            $data['offer'] = $this->modelData($offer, $offerFields);
            $data += $this->attributeData($root, $offer, $ids);
            if (in_array($scope, ['offer','offer-edit'], true)) {
                $data['colors'] = $this->rows(DB::table('product_color_rows')->where('product_id', $offerId),
                    ['product_id', 'id', 'color_element_id', 'color_solution_id', 'sort_order']);
                $data['stocks'] = $this->rows(DB::table('product_warehouse_stocks')->where('product_id', $offerId),
                    ['product_id', 'warehouse_id', 'id', 'quantity']);
                $data['media'] = $this->rows(DB::table('media')->where('model_type', $root->getMorphClass())->where('model_id', $offerId)->whereIn('collection_name', ['images', 'gallery']),
                    ['model_id', 'id', 'uuid', 'collection_name', 'file_name', 'disk', 'order_column', 'custom_properties']);
            }
            if ($scope === 'root') {
                $data['variants'] = $this->rows(DB::table('products')->where('parent_product_id', $rootId),
                    ['id', 'parent_product_id', 'state', 'is_variable']);
                $data['variant_labels'] = $this->rows(DB::table('product_product_attributes')->whereIn('product_id', $this->ids($data['variants'], 'id'))
                    ->whereIn('attribute_id', DB::table('product_attributes')->where('slug', Attribute::SLUG_VARIANT)->select('id')),
                    ['product_id', 'attribute_id', 'attribute_value_id', 'custom_value', 'sort_order']);
                // Привязываемые карточки заблокированы; сервис привязки повторно проверяет их состояние.
                $this->rows(DB::table('products')->whereIn('id', array_diff($selectedSkuIds, $ids)), ['id', 'parent_product_id']);
            }
        }
        if ($scope !== 'kit' && ! $root->is_sellable_bundle) {
            // Считываем режим после блокирующих чтений агрегата: в MySQL обычное
            // чтение впервые создаёт согласованный snapshot для последующего fill.
            $data['warehouse_accounting'] = app(ProductStockSettings::class)->usesWarehouseAccounting();
            if (in_array($scope, ['offer','offer-edit'], true) && ! $data['warehouse_accounting']) {
                // В общем режиме stock является редактируемым полем, а не производным остатком.
                $data['offer']['stock'] = $offer->getRawOriginal('stock');
                ksort($data['offer']);
                unset($data['stocks']);
            }
        }
        return [hash('sha256', serialize($data)), $root, $offer, $this->sectionHashes($data)];
    }

    private function attributeData(Product $root, Product $offer, array $ids): array
    {
        $data = [];
        $data['attributes'] = $this->rows(DB::table('product_product_attributes')->whereIn('product_id', $ids),
            ['product_id', 'attribute_id', 'attribute_value_id', 'custom_value', 'sort_order']);
        $data['axes'] = $this->rows(DB::table('product_variation_attribute_selection')->where('product_id', $root->id),
            ['product_id', 'attribute_id']);
        $data['taxons'] = $this->rows(DB::table('model_taxons')->where('model_type', $root->getMorphClass())->where('model_id', $root->id),
            ['model_id', 'taxon_id']);

        $categoryIds = $this->ids($data['taxons'], 'taxon_id');
        $pending = $categoryIds;
        $categories = [];
        // Один пакет на уровень дерева, не отдельный запрос на каждую категорию.
        while ($pending !== []) {
            $rows = $this->rows(DB::table('taxons')->whereIn('id', $pending), ['id', 'parent_id']);
            $pending = [];
            foreach ($rows as $row) {
                $categories[(int) $row['id']] = $row;
                if (($parentId = (int) $row['parent_id']) && ! isset($categories[$parentId])) {
                    $pending[] = $parentId;
                }
            }
            $pending = array_values(array_diff(array_unique($pending), array_keys($categories)));
        }
        ksort($categories);
        $data['categories'] = $categories;
        $data['categoryAxes'] = $this->rows(DB::table('category_variation_attributes')->whereIn('category_id', array_keys($categories)),
            ['category_id', 'attribute_id']);

        $attrIds = array_unique(array_merge($this->ids($data['attributes'], 'attribute_id'), $this->ids($data['axes'], 'attribute_id'),
            $this->ids($data['categoryAxes'], 'attribute_id')));
        $axisIds = $this->ids($data['axes'], 'attribute_id');
        $fallback = $axisIds === [] && $categoryIds === [];
        if ($axisIds === []) {
            // Сохраняем совместимость с выбором первой категории и fallback на глобальные оси.
            foreach ($categoryIds as $categoryId) {
                $seen = [];
                $found = false;
                while ($categoryId && ! isset($seen[$categoryId])) {
                    $seen[$categoryId] = true;
                    $axes = $this->ids(array_filter($data['categoryAxes'], fn ($row) => (int) $row['category_id'] === $categoryId), 'attribute_id');
                    if ($axes !== []) {
                        $axisIds = array_merge($axisIds, $axes);
                        $found = true;
                        break;
                    }
                    $categoryId = (int) ($categories[$categoryId]['parent_id'] ?? 0);
                }
                $fallback = $fallback || ! $found;
            }
        }
        $definitions = DB::table('product_attributes')->where('slug', '!=', Attribute::SLUG_LEGACY_COLOR)
            ->where(function ($query) use ($attrIds, $fallback): void {
                $query->whereIn('id', $attrIds)->orWhere('slug', Attribute::SLUG_VARIANT);
                if ($fallback) {
                    $query->orWhere('is_use_in_variations', true);
                }
            });
        $data['definitions'] = $this->rows($definitions, ['id', 'slug', 'name', 'type', 'is_use_in_variations', 'is_multiple', 'allow_custom_value', 'is_required', 'sort_order']);
        foreach ($data['definitions'] as $definition) {
            if ($definition['slug'] === Attribute::SLUG_VARIANT || ($fallback && $definition['is_use_in_variations'])) {
                $axisIds[] = (int) $definition['id'];
            }
        }
        $own = array_values(array_filter($data['attributes'], fn ($row) => (int) $row['product_id'] === (int) $offer->id));
        $data['variant_attributes'] = array_values(array_filter($own, fn ($row) => in_array((int) $row['attribute_id'], $axisIds, true)));
        $data['offer_attributes'] = array_values(array_filter($own, fn ($row) => ! in_array((int) $row['attribute_id'], $axisIds, true)));
        $data['values'] = $this->rows(DB::table('product_attribute_values')->whereIn('id', $this->ids($data['attributes'], 'attribute_value_id')),
            ['id', 'attribute_id', 'value']);
        return $data;
    }

    private function kitData(Product $root, Product $offer, array $selectedSkuIds): array
    {
        $rootId = (int) $root->id;
        $offerId = (int) $offer->id;
        $fields = ['id', 'parent_product_id', 'state', 'is_variable', 'is_sellable_bundle'];
        $offerFields = [...$fields, 'bundle_price'];
        if ($rootId === $offerId && ! $root->isVariable()) {
            $offerFields[] = 'price'; // Физический основной SKU простого комплекта.
        }
        $data = [
            'root' => $this->modelData($root, $fields),
            'offer' => $this->modelData($offer, $offerFields),
            'bundle_price' => $offer->getRawOriginal('bundle_price'),
            'bundle_mode' => $root->getRawOriginal('is_sellable_bundle'),
            'groups' => $this->rows(DB::table('sellable_bundle_groups')->where('product_id', $rootId),
                ['product_id', 'component_group_id', 'sort_order']),
            'components' => $this->rows(DB::table('sellable_bundle_components')->where('product_id', $offerId),
                ['product_id', 'component_product_id', 'quantity', 'sort_order']),
        ];
        $ids = [$rootId, $offerId];
        $currentIds = array_values(array_unique(array_diff(array_merge($this->ids($data['groups'], 'component_group_id'),
            $this->ids($data['components'], 'component_product_id')), $ids)));
        $allDeps = array_values(array_unique(array_diff(array_merge($currentIds, array_filter(array_map('intval', $selectedSkuIds))), $ids)));
        $depFields = ['id', 'parent_product_id', 'state', 'is_variable', 'is_sellable_bundle', 'name', 'sku', 'price'];
        $deps = $this->rows(DB::table('products')->whereIn('id', $allDeps), $depFields);
        $current = array_values(array_filter($deps, fn ($row) => in_array((int) $row['id'], $currentIds, true)));
        // Цена группы вариативного товара — производная от соседних ТП, а не цена выбранного SKU.
        foreach ($current as &$dep) {
            if ($dep['parent_product_id'] === null && $dep['is_variable']) {
                unset($dep['price']);
            }
        }
        unset($dep);
        $currentParents = $this->ids($current, 'parent_product_id');
        $allParents = array_values(array_unique(array_diff($this->ids($deps, 'parent_product_id'), array_merge($ids, $allDeps))));
        $parents = $this->rows(DB::table('products')->whereIn('id', $allParents), $fields);
        $depParents = array_values(array_filter(array_merge($deps, $parents), fn ($row) => in_array((int) $row['id'], $currentParents, true)));
        $depParents = array_map(fn (array $row) => Arr::only($row, $fields), $depParents);
        usort($depParents, fn ($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        $data['dependencies'] = $current;
        $data['dependencyParents'] = $depParents;
        $dependencyComponents = $this->rows(DB::table('sellable_bundle_components')->whereIn('product_id', $allDeps),
            ['product_id', 'component_product_id', 'quantity', 'sort_order']);
        $data['dependencyComponents'] = array_values(array_filter($dependencyComponents, fn ($row) => in_array((int) $row['product_id'], $currentIds, true)));
        return $data;
    }

    private function sectionHashes(array $data): array
    {
        $sections = ['offer_attributes' => 'offer_attributes', 'variant_attributes' => 'variant_attributes', 'axes' => 'variation_axes', 'taxons' => 'categories',
            'colors' => 'color_rows', 'stocks' => 'warehouse_stocks', 'media' => 'images_gallery',
            'groups' => 'bundle_groups', 'components' => 'bundle_components', 'bundle_price' => 'bundle_price', 'bundle_mode' => 'bundle_mode',
            'variants' => 'variants', 'variant_labels' => 'variant_labels'];
        $result = [];
        foreach ($sections as $section => $field) {
            if (array_key_exists($section, $data)) {
                $result[$field] = hash('sha256', serialize($data[$section]));
            }
        }
        return $result;
    }
}
