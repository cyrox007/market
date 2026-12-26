<?php

namespace App\Services\Product;

use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Simple kit: physical root SKU + extras on root.
 * Variable kit: root is an editorial group, selected child offer is a VIRTUAL kit
 * and owns a complete mapping from every allowed component group to a real SKU.
 * Only real component SKUs enter pricing, shipping, stock, order items and 1C.
 */
class SellableBundle
{
    public function componentIsSellable(Product $sku, Product $owner, ?bool $hasComponents = null): bool
    {
        if ($sku->is($owner) || (int) $sku->parent_product_id === (int) $owner->id) {
            return false;
        }
        // A kit or any kit offer must never be a physical component of another kit.
        if ($sku->is_sellable_bundle || $sku->parentProduct?->is_sellable_bundle
            || ($hasComponents ?? $this->hasComponents($sku))) {
            return false;
        }
        if ($sku->isVariable() && ! $sku->isVariant()) {
            return false;
        }
        return $sku->getRawOriginal('state') === Product::ACTIVE
            && (! $sku->isVariant() || $sku->parentProduct?->getRawOriginal('state') === Product::ACTIVE);
    }

    public function groupIsEligible(Product $group, Product $root): bool
    {
        return ! $group->isVariant() && ! $group->is($root)
            && $group->getRawOriginal('state') === Product::ACTIVE
            && ! $group->is_sellable_bundle && ! $this->hasComponents($group);
    }

    private function hasComponents(Product $product): bool
    {
        $parts = $product->sellableBundleComponents();
        return DB::transactionLevel() > 0 ? $parts->lockForUpdate()->first() !== null : $parts->exists();
    }

    private function groupForSku(Product $sku): int
    {
        return (int) ($sku->parent_product_id ?: $sku->id);
    }

    /**
     * Called by the variation's own modal. Every selected root group must be mapped
     * to one concrete, active SKU; no silent matching by color name is allowed.
     */
    public function saveOfferComposition(Product $offer, array $rows): void
    {
        DB::transaction(function () use ($offer, $rows): void {
            $root = Product::query()->lockForUpdate()->findOrFail($offer->parent_product_id);
            $current = Product::query()->lockForUpdate()->findOrFail($offer->id);
            if (! $root->isVariable() || (int) $current->parent_product_id !== (int) $root->id) {
                throw ValidationException::withMessages(['components' => 'Выберите предложение вариативного комплекта.']);
            }
            $offer->setRawAttributes($current->getRawOriginal(), true)->setRelations([]);
            $groups = $root->sellableBundleGroups()->lockForUpdate()->get();
            if ($groups->isEmpty() || $groups->count() > 29 || count($rows) !== $groups->count()) {
                throw ValidationException::withMessages(['components' => 'Сначала настройте группы составляющих в корневой карточке.']);
            }
            $allowed = $groups->pluck('id')->map(fn ($id) => (int) $id)->all();
            // Состав читается пакетно под блокировками: не по запросу на каждую группу.
            $skuIds = array_values(array_unique(array_filter(array_map(fn ($row) => (int) ($row['product_id'] ?? 0), $rows))));
            $skus = Product::query()->whereIn('id', $skuIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $parents = Product::query()->whereIn('id', $skus->pluck('parent_product_id')->filter()->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $componentOwners = DB::table('sellable_bundle_components')->whereIn('product_id', $skuIds)->orderBy('product_id')->lockForUpdate()->pluck('product_id')->map(fn ($id) => (int) $id)->flip();
            $selected = [];
            foreach ($rows as $row) {
                $groupId = (int) ($row['group_id'] ?? 0);
                $sku = $skus->get((int) ($row['product_id'] ?? 0));
                if ($sku) {
                    $sku->setRelation('parentProduct', $parents->get($sku->parent_product_id));
                }
                $qty = filter_var($row['quantity'] ?? null, FILTER_VALIDATE_INT);
                if (! in_array($groupId, $allowed, true) || isset($selected[$groupId])
                    || ! $sku || $this->groupForSku($sku) !== $groupId
                    || ! $this->componentIsSellable($sku, $root, $componentOwners->has((int) $sku->id))
                    || ! $qty || $qty < 1 || $qty > 1000) {
                    throw ValidationException::withMessages(['components' => 'Для каждой группы выберите подходящий активный SKU и количество.']);
                }
                $selected[$groupId] = ['product_id' => (int) $sku->id, 'quantity' => $qty];
            }
            if (count($selected) !== count($allowed)) {
                throw ValidationException::withMessages(['components' => 'Каждая группа должна иметь своё торговое предложение.']);
            }
            $sync = [];
            foreach ($allowed as $i => $groupId) {
                $row = $selected[$groupId];
                $sync[$row['product_id']] = ['quantity' => $row['quantity'], 'sort_order' => $i];
            }
            $offer->sellableBundleComponents()->sync($sync);
            $offer->setRelation('parentProduct', $root);
            $this->syncBasePrice($offer);
            $root->flushCache();
            $offer->flushCache();
            Product::flushAllProductCaches();
        });
    }

    /**
     * Base catalogue price (before region/customer promotions) of the virtual offer.
     * Kept in products.price for search/listings; checkout always recalculates from
     * real SKUs through PricingEngine instead of trusting this denormalized value.
     */
    public function syncBasePrice(Product $offer): void
    {
        if (! $offer->parent_product_id) {
            return;
        }
        DB::transaction(function () use ($offer): void {
            $root = Product::query()->lockForUpdate()->find($offer->parent_product_id);
            $current = Product::query()->lockForUpdate()->find($offer->id);
            if (! $root || ! $current || ! $root->isVariable() || (int) $current->parent_product_id !== (int) $root->id) {
                return;
            }
            $rows = $current->sellableBundleComponents()->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                return;
            }
            $price = $current->bundle_price !== null ? (float) $current->bundle_price
                : round((float) $rows->sum(fn (Product $sku) => (float) $sku->price * (int) $sku->pivot->quantity), 2);
            $current->updateQuietly(['price' => $price, 'stock' => 0, 'backorder' => false]);
            $offer->setRawAttributes($current->getRawOriginal(), true)->setRelations(['parentProduct' => $root]);
            Product::syncParentPriceFromVariants($root);
        });
    }

    public function syncOffersUsingComponent(int $componentSkuId): void
    {
        $offerIds = DB::table('sellable_bundle_components')
            ->where('component_product_id', $componentSkuId)->pluck('product_id');
        foreach (Product::with('parentProduct')->whereIn('id', $offerIds)->get() as $offer) {
            if ($offer->isVariant() && $offer->parentProduct?->isVariable()) {
                $this->syncBasePrice($offer);
            }
        }
    }

    /** @return array{bundle_id:int,primary_sku_id:int,bundle_quantity:int,items:array,components:array} */
    public function composition(int $bundleId, ?int $primarySkuId, int $quantity = 1, bool $lockWhenTransaction = true): array
    {
        if ($quantity < 1 || $quantity > 1000) {
            throw ValidationException::withMessages(['quantity' => 'Количество комплекта должно быть от 1 до 1000.']);
        }
        $root = Product::query()->active()->whereNull('parent_product_id')
            ->when($lockWhenTransaction && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())
            ->findOrFail($bundleId);
        if (! $root->is_sellable_bundle) {
            throw ValidationException::withMessages(['bundle_id' => 'Этот товар не продаётся комплектом.']);
        }
        $variable = $root->isVariable() && $root->variants()->exists();
        if ($variable) {
            $offer = $primarySkuId ? Product::query()->active()
                ->where('parent_product_id', $root->id)
                ->when($lockWhenTransaction && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())
                ->find($primarySkuId) : null;
            if (! $offer) {
                throw ValidationException::withMessages(['primary_sku_id' => 'Выберите торговое предложение комплекта.']);
            }
            $groups = $root->sellableBundleGroups()
                ->when($lockWhenTransaction && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
            if ($groups->isEmpty() || $groups->count() > 29) {
                throw ValidationException::withMessages(['bundle_id' => 'Для комплекта не настроены группы составляющих.']);
            }
            $parts = $offer->sellableBundleComponents()->with('parentProduct')
                ->when($lockWhenTransaction && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
            if ($parts->count() !== $groups->count()) {
                throw ValidationException::withMessages(['primary_sku_id' => 'Состав этого торгового предложения не заполнен.']);
            }
            $allowedGroups = $groups->pluck('id')->map(fn ($id) => (int) $id)->all();
            $seen = [];
            $items = [];
            $components = [];
            foreach ($parts as $sku) {
                $groupId = $this->groupForSku($sku);
                if (! in_array($groupId, $allowedGroups, true) || isset($seen[$groupId])
                    || ! $this->componentIsSellable($sku, $root)) {
                    throw ValidationException::withMessages(['primary_sku_id' => 'Состав торгового предложения устарел. Обновите его в админке.']);
                }
                $seen[$groupId] = true;
                $this->appendComponent($items, $components, $sku, (int) $sku->pivot->quantity, $quantity, $groupId);
            }
            if (count($seen) !== count($allowedGroups)) {
                throw ValidationException::withMessages(['primary_sku_id' => 'Не все группы составляющих настроены.']);
            }
            // Neither the parent nor the virtual bundle offer has its own stock or 1C line.
            return ['bundle_id' => (int) $root->id, 'primary_sku_id' => (int) $offer->id,
                'bundle_quantity' => $quantity, 'items' => $items, 'components' => $components];
        }

        if ($primarySkuId !== null && $primarySkuId !== (int) $root->id) {
            throw ValidationException::withMessages(['primary_sku_id' => 'Неверный SKU основного товара.']);
        }
        $items = [];
        $components = [];
        $this->appendComponent($items, $components, $root, 1, $quantity, (int) $root->id, 'primary');
        $parts = $root->sellableBundleComponents()->with('parentProduct')
            ->when($lockWhenTransaction && DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        if ($parts->isEmpty() || $parts->count() > 29) {
            throw ValidationException::withMessages(['bundle_id' => 'Не задан корректный состав комплекта.']);
        }
        foreach ($parts as $sku) {
            if (! $this->componentIsSellable($sku, $root)) {
                throw ValidationException::withMessages(['bundle_id' => 'Компонент недоступен.']);
            }
            $this->appendComponent($items, $components, $sku, (int) $sku->pivot->quantity, $quantity);
        }
        return ['bundle_id' => (int) $root->id, 'primary_sku_id' => (int) $root->id,
            'bundle_quantity' => $quantity, 'items' => $items, 'components' => $components];
    }

    private function appendComponent(array &$items, array &$components, Product $sku, int $units, int $sets,
        ?int $groupId = null, string $role = 'component'): void
    {
        if ($units < 1 || $units > 1000 || $units * $sets > 1000) {
            throw ValidationException::withMessages(['quantity' => 'Количество компонентов превышает допустимое.']);
        }
        $items[] = ['product_id' => (int) $sku->id, 'quantity' => $units * $sets];
        $components[] = [
            'product_id' => (int) $sku->id, 'sku' => (string) $sku->sku, 'name' => (string) $sku->name,
            'component_group_id' => $groupId, 'quantity_per_bundle' => $units, 'role' => $role,
        ];
    }

    public function quote(int $bundleId, ?int $primarySkuId, int $quantity = 1, ?ShippingLocation $region = null): array
    {
        $composition = $this->composition($bundleId, $primarySkuId, $quantity);
        $lines = app(BundlePricing::class)->pricedItems($composition,
            app(\App\Services\Order\DirectCheckout::class)->items($composition['items']), $region);
        $rows = $this->pricedComponents($lines);
        $subtotal = round(array_sum(array_column($rows, 'total')), 2);
        if ($subtotal <= 0) {
            throw ValidationException::withMessages(['bundle_price' => 'Укажите положительную цену комплекта или его составляющих.']);
        }
        return [...$composition, 'subtotal' => $subtotal, 'priced_components' => $rows,
            'pricing_signature' => app(\App\Services\Order\CheckoutPriceIdentity::class)->signature($lines, $composition)];
    }

    /** Public display only; never expose internal offer/line snapshots. */
    public function pricedComponents(array $lines): array
    {
        $skus = Product::whereIn('id', array_column($lines, 'product_id'))->get()->keyBy('id');
        return collect($lines)->groupBy('product_id')->map(function ($group, $id) use ($skus): array {
            $quantity = $group->sum('quantity');
            $total = round($group->sum(fn ($row) => $row['price'] * $row['quantity']), 2);
            return ['product_id' => (int) $id, 'sku' => $skus[$id]->sku, 'name' => $skus[$id]->name,
                'quantity' => $quantity, 'unit_price' => $total / $quantity, 'total' => $total,
                'price_allocations' => $group->map(fn ($row) => ['quantity' => $row['quantity'], 'unit_price' => $row['price']])->values()->all()];
        })->values()->all();
    }

    /**
     * Coarse catalogue availability on ONE warehouse for the whole composition.
     * Destination-specific delivery/pickup is rechecked by WarehouseDeliveryQuote
     * and locked by WarehouseOrderStock in the order transaction.
     */
    /** Physical stock and permission to order are separate catalogue signals. */
    public function canOrder(array $items): bool
    {
        $capacity = $this->orderableSets($items);
        return $capacity === null || $capacity > 0;
    }

    /** null means that every component can be ordered without a finite stock bound. */
    public function orderableSets(array $items): ?int
    {
        if ($items === []) { return 0; }
        $units = collect($items)->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
        $products = Product::whereIn('id', $units->keys())->active()->get()->keyBy('id');
        if ($products->count() !== $units->count()) { return 0; }
        $sources = \App\Models\Inventory\Warehouse::where('is_active', true)->with([
            'productStocks' => fn ($q) => $q->whereIn('product_id', $units->keys()),
            'productAvailabilities' => fn ($q) => $q->whereIn('product_id', $units->keys()),
        ])->get();
        $capacityAt = function ($source, int $id) use ($products): int {
            $sku = $products[$id];
            if ($sku->isVariant() && $sku->parentProduct?->getRawOriginal('state') !== Product::ACTIVE) { return 0; }
            if ($source->stock_mode === 'availability') {
                $row = $source->productAvailabilities->firstWhere('product_id', $id);
                return $row && ($row->available_to_order || $sku->backorder) ? PHP_INT_MAX : 0;
            }
            if ($source->stock_mode !== 'quantity') { return 0; }
            $row = $source->productStocks->firstWhere('product_id', $id);
            if (! $row) { return 0; }
            if ($sku->backorder) { return PHP_INT_MAX; }
            return max(0, (int) floor(app(\App\Services\Inventory\CartStockReservations::class)
                ->available($source->id, $id, (float) $row->quantity)));
        };
        if (config('bundles.multi_warehouse_enabled', false)) {
            $capacity = PHP_INT_MAX;
            foreach ($units as $id => $quantity) {
                $total = 0;
                foreach ($sources as $source) {
                    $available = $capacityAt($source, (int) $id);
                    if ($available === PHP_INT_MAX) { $total = PHP_INT_MAX; break; }
                    $total += $available;
                }
                $capacity = min($capacity, $total === PHP_INT_MAX ? PHP_INT_MAX : intdiv($total, $quantity));
            }
        } else {
            $capacity = 0;
            foreach ($sources as $source) {
                $at = PHP_INT_MAX;
                foreach ($units as $id => $quantity) {
                    $available = $capacityAt($source, (int) $id);
                    $at = min($at, $available === PHP_INT_MAX ? PHP_INT_MAX : intdiv($available, $quantity));
                }
                $capacity = max($capacity, $at);
            }
        }
        return $capacity === PHP_INT_MAX ? null : $capacity;
    }

    public function availableSets(array $items): int
    {
        if (! config('bundles.multi_warehouse_enabled', false)) {
            return $this->singleWarehouseAvailableSets($items);
        }
        if ($items === []) {
            return 0;
        }
        // Every concrete SKU has its own stock. Different SKU groups may be
        // sourced from different warehouses; NEVER count the virtual kit offer.
        // Sum physical free units before dividing by the quantity per set.
        $units = collect($items)->groupBy('product_id')->map(fn ($rows): int => (int) $rows->sum('quantity'));
        $warehouses = \App\Models\Inventory\Warehouse::query()->where('is_active', true)
            ->with([
                'productStocks' => fn ($q) => $q->whereIn('product_id', $units->keys()),
                'productAvailabilities' => fn ($q) => $q->whereIn('product_id', $units->keys()),
            ])->get();
        $availableSets = PHP_INT_MAX;
        foreach ($units as $skuId => $unitsPerSet) {
            $freeUnits = 0;
            foreach ($warehouses as $warehouse) {
                if ($warehouse->stock_mode === 'quantity') {
                    $stock = $warehouse->productStocks->firstWhere('product_id', $skuId);
                    if ($stock) {
                        $free = app(\App\Services\Inventory\CartStockReservations::class)
                            ->available((int) $warehouse->id, (int) $skuId, (float) $stock->quantity);
                        $freeUnits += max(0, (int) floor($free));
                    }
                }
            }
            $availableSets = min($availableSets, (int) floor($freeUnits / $unitsPerSet));
            if ($availableSets === 0) {
                return 0;
            }
        }
        return $availableSets === PHP_INT_MAX ? 0 : $availableSets;
    }

    private function singleWarehouseAvailableSets(array $items): int
    {
        if ($items === []) {
            return 0;
        }
        $units = collect($items)->groupBy('product_id')->map(fn ($rows): int => (int) $rows->sum('quantity'));
        $warehouses = \App\Models\Inventory\Warehouse::query()->where('is_active', true)
            ->with([
                'productStocks' => fn ($q) => $q->whereIn('product_id', $units->keys()),
                'productAvailabilities' => fn ($q) => $q->whereIn('product_id', $units->keys()),
            ])->get();
        $best = 0;
        foreach ($warehouses as $warehouse) {
            if ($warehouse->stock_mode !== 'quantity') {
                continue;
            }
            $stocks = $warehouse->productStocks->keyBy('product_id');
            $sets = PHP_INT_MAX;
            foreach ($units as $id => $qty) {
                $stock = $stocks->get($id);
                if (! $stock) {
                    $sets = 0;
                    break;
                }
                $available = app(\App\Services\Inventory\CartStockReservations::class)
                    ->available((int) $warehouse->id, (int) $id, (float) $stock->quantity);
                $sets = min($sets, (int) floor($available / $qty));
            }
            $best = max($best, $sets);
        }
        return max(0, $best);
    }


    public function assertMatches(array $composition, array $submitted): void
    {
        $normalize = static function (array $items): array {
            $amounts = [];
            foreach ($items as $item) {
                $id = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
                $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);
                if (! $id || ! $qty || $qty < 1 || $qty > 1000) {
                    throw ValidationException::withMessages(['items' => 'Неверный состав комплекта.']);
                }
                $amounts[$id] = ($amounts[$id] ?? 0) + $qty;
            }
            ksort($amounts);
            return $amounts;
        };
        if ($normalize($composition['items']) !== $normalize($submitted)) {
            throw ValidationException::withMessages(['items' => 'Состав комплекта изменился. Обновите оформление заказа.']);
        }
    }
}
