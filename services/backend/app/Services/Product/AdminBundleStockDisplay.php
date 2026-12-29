<?php

namespace App\Services\Product;

use App\Models\Inventory\ProductWarehouseStock;
use App\Models\Product\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only projection for a rendered admin page. Virtual offers own no physical stock. */
final class AdminBundleStockDisplay
{
    private const PROJECTION = 'admin_bundle_stock_display';

    private function cache(): \WeakMap
    {
        // Request-local object identities; never persist/serialize a synthetic
        // relationship or share inventory projections with another request.
        $attributes = request()->attributes;
        if (! $attributes->has(self::PROJECTION)) { $attributes->set(self::PROJECTION, new \WeakMap); }
        return $attributes->get(self::PROJECTION);
    }

    /** @return array{product: Product, matched: bool, bundle: ?array} */
    public function forRecord(Product $record, iterable $page, ?string $search = null): array
    {
        $search = trim((string) $search);
        $cache = $this->cache();
        if (($cache[$record]['search'] ?? null) !== $search) {
            $records = collect($page)->keyBy('id');
            $records[$record->id] = $record;
            $this->prepare($records->values(), $search);
        }

        return $cache[$record];
    }

    /** @param Collection<int, Product> $records */
    private function prepare(Collection $records, ?string $search): void
    {
        $search = trim((string) $search);
        // Exact SKU/code lookup is represented by its one parent row. Partial
        // or ambiguous lookup must not silently choose an arbitrary offer.
        $matches = collect();
        if ($search !== '') {
            $parents = $records->filter(fn (Product $p) => ! $p->isVariant())->pluck('id');
            $matches = Product::whereIn('parent_product_id', $parents)
                ->where(fn ($q) => $q->where('sku', $search)->orWhere('external_id', $search))
                ->with('warehouseStocks.warehouse')->get()->groupBy('parent_product_id');
        }
        $display = $records->mapWithKeys(function (Product $p) use ($matches, $search): array {
            $exact = $matches->get($p->id, collect())->filter(fn (Product $sku) => $this->matchesCode($sku, $search));
            $match = ! $this->matchesCode($p, $search) && $exact->count() === 1 ? $exact->first() : null;
            return [$p->id => ['product' => $match ?? $p, 'matched' => $match !== null, 'bundle' => null, 'search' => $search]];
        });
        $rootIds = $display->map(fn (array $row) => $row['product']->parent_product_id ?: $row['product']->id)->unique();
        $roots = Product::whereIn('id', $rootIds)->where('is_variable', true)->where('is_sellable_bundle', true)
            ->whereNull('parent_product_id')->with('sellableBundleGroups')->get()->keyBy('id');
        if ($roots->isNotEmpty()) {
            $rootRows = $display->filter(fn (array $row) => ! $row['product']->isVariant() && $roots->has($row['product']->id))
                ->map(fn (array $row) => $row['product']->id)->unique();
            $offerRows = $display->filter(fn (array $row) => $roots->has($row['product']->parent_product_id))
                ->map(fn (array $row) => $row['product']->id)->unique();
            $offers = Product::where(function ($q) use ($rootRows, $offerRows): void {
                $q->whereIn('id', $offerRows)->orWhere(fn ($q) => $q->whereIn('parent_product_id', $rootRows)->active());
            })->with(['sellableBundleComponents' => fn ($q) => $q->with('parentProduct')->withExists('sellableBundleComponents')])->get();
            $compositions = [];
            foreach ($offers as $offer) {
                $root = $roots->get($offer->parent_product_id);
                $compositions[$offer->id] = $this->componentUnits($root, $offer);
            }
            $componentIds = collect($compositions)->filter()->flatMap(fn ($units) => array_keys($units))->unique()->values();
            $stocks = ProductWarehouseStock::whereIn('product_id', $componentIds)
                ->whereHas('warehouse', fn ($q) => $q->where('is_active', true)->where('stock_mode', 'quantity'))
                ->with('warehouse:id,name')->get();
            // Same free-quantity equation as CartStockReservations::available,
            // batched for the page and excluding NO buyer's reservation in admin.
            $cart = DB::table('cart_stock_reservations')->whereIn('product_id', $componentIds)->where('expires_at', '>', now())
                ->selectRaw('product_id, warehouse_id, SUM(quantity) AS quantity')->groupBy('product_id', 'warehouse_id')->get()
                ->keyBy(fn ($row) => $row->product_id.':'.$row->warehouse_id);
            $stocks = $stocks->groupBy('product_id');
            $projected = [];
            foreach ($offers as $offer) {
                $projected[$offer->id] = $this->offerProjection($compositions[$offer->id], $stocks, $cart);
            }
            foreach ($display as $id => $row) {
                $p = $row['product'];
                if ($roots->has($p->id)) {
                    $variants = $offers->where('parent_product_id', $p->id)->map(fn (Product $o) => $projected[$o->id]);
                    $row['bundle'] = $this->parentProjection($variants);
                } elseif ($roots->has($p->parent_product_id)) {
                    $row['bundle'] = $projected[$p->id] ?? $this->offerProjection(null, collect(), collect());
                }
                $display[$id] = $row;
            }
        }
        foreach ($records as $record) {
            $this->cache()[$record] = $display[$record->id];
        }
    }

    private function matchesCode(Product $p, string $search): bool
    {
        if ($search === '') { return false; }
        $search = mb_strtolower($search);
        return $search === mb_strtolower((string) $p->sku) || $search === mb_strtolower((string) $p->external_id);
    }

    /** Same variable-kit composition constraints as SellableBundle::composition, without row-by-row queries. */
    private function componentUnits(?Product $root, Product $offer): ?array
    {
        if (! $root || $root->getRawOriginal('state') !== Product::ACTIVE || $offer->getRawOriginal('state') !== Product::ACTIVE) {
            return null;
        }
        $groups = $root->sellableBundleGroups->pluck('id')->map(fn ($id) => (int) $id)->all();
        $parts = $offer->sellableBundleComponents;
        if ($groups === [] || count($groups) > 29 || $parts->count() !== count($groups)) { return null; }
        $seen = []; $units = [];
        foreach ($parts as $sku) {
            $groupId = (int) ($sku->parent_product_id ?: $sku->id);
            $qty = (int) $sku->pivot->quantity;
            if (! in_array($groupId, $groups, true) || isset($seen[$groupId]) || $qty < 1 || $qty > 1000
                || ! app(SellableBundle::class)->componentIsSellable($sku, $root, (bool) $sku->sellable_bundle_components_exists)) {
                return null;
            }
            $seen[$groupId] = true;
            $units[$sku->id] = $qty;
        }
        return $units;
    }

    /** One component balance is shared among all variants, never summed across offers. */
    private function offerProjection(?array $units, Collection $stocks, Collection $cart): array
    {
        $projection = ['total' => 0, 'warehouses' => [], 'parent' => false, 'configured' => $units !== null];
        if (! $units) { return $projection; }
        $balances = []; $names = [];
        foreach ($units as $id => $qty) {
            foreach ($stocks->get($id, collect()) as $stock) {
                $warehouse = (int) $stock->warehouse_id;
                $names[$warehouse] = $stock->warehouse?->name ?? 'Склад #'.$warehouse;
                $reserved = (float) ($stock->reserved_quantity ?? 0);
                $cartReserved = (float) ($cart->get($id.':'.$warehouse)->quantity ?? 0);
                $balances[$warehouse][$id] = max(0, (int) floor((float) $stock->quantity - $reserved - $cartReserved));
            }
        }
        ksort($names);
        foreach ($names as $warehouse => $name) {
            $count = min(array_map(fn ($id) => intdiv($balances[$warehouse][$id] ?? 0, $units[$id]), array_keys($units)));
            $projection['warehouses'][$warehouse] = ['name' => $name, 'count' => $count];
            $projection['total'] = max($projection['total'], $count);
        }
        if (config('bundles.multi_warehouse_enabled', false)) {
            $projection['total'] = min(array_map(fn ($id) => intdiv(array_sum(array_column($balances, $id)), $units[$id]), array_keys($units)));
        }
        return $projection;
    }

    private function parentProjection(Collection $variants): array
    {
        $result = ['total' => 0, 'warehouses' => [], 'parent' => true, 'configured' => false];
        foreach ($variants as $variant) {
            $result['configured'] = $result['configured'] || $variant['configured'];
            $result['total'] = max($result['total'], $variant['total']);
            foreach ($variant['warehouses'] as $id => $warehouse) {
                if (! isset($result['warehouses'][$id]) || $warehouse['count'] > $result['warehouses'][$id]['count']) {
                    $result['warehouses'][$id] = $warehouse;
                }
            }
        }
        ksort($result['warehouses']);
        return $result;
    }

    public function warehouseHtml(array $projection): string
    {
        if (! $projection['configured']) { return '<span class="text-gray-400 text-xs">Состав не настроен</span>'; }
        if ($projection['warehouses'] === []) { return '—'; }
        return collect($projection['warehouses'])->map(fn ($row) => e($row['name']).': '.$row['count'])->implode('<br>');
    }
}
