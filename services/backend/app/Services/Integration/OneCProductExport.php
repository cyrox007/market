<?php

namespace App\Services\Integration;

use App\Models\Inventory\SourceProductAvailability;
use App\Models\Product\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Current catalog and warehouse state, not a customer-specific quote. */
class OneCProductExport
{
    public function rows(Collection $products): array
    {
        if ($products->isEmpty()) {
            return [];
        }

        $ids = $products->pluck('id')->all();
        // Mirror CartStockReservations::available for the machine reader
        // (no own cart to exclude), but fetch reservations for a whole page.
        $cartReservations = DB::table('cart_stock_reservations')
            ->whereIn('product_id', $ids)->where('expires_at', '>', now())
            ->selectRaw('product_id, warehouse_id, SUM(quantity) AS quantity')
            ->groupBy('product_id', 'warehouse_id')->get()
            ->keyBy(fn ($row) => $row->product_id.':'.$row->warehouse_id);

        $sources = SourceProductAvailability::query()->whereIn('product_id', $ids)
            ->whereHas('warehouse', fn ($warehouse) => $warehouse
                ->where('is_active', true)->where('stock_mode', 'availability'))
            ->get()->groupBy('product_id');

        return $products->map(function (Product $product) use ($cartReservations, $sources): array {
            $virtual = (bool) ($product->isVariant()
                ? $product->parentProduct?->is_sellable_bundle : $product->is_sellable_bundle);
            $group = ! $product->isVariant() && ($product->isVariable() || $product->variants_exists);
            $hasOwnStock = ! $virtual && ! $group;
            $stocks = ! $hasOwnStock ? collect() : $product->warehouseStocks->map(function ($stock) use ($cartReservations): array {
                $physical = (float) $stock->quantity;
                $reserved = (float) ($stock->reserved_quantity ?? 0);
                $cart = (float) ($cartReservations->get($stock->product_id.':'.$stock->warehouse_id)->quantity ?? 0);

                return [
                    'warehouse_id' => (int) $stock->warehouse_id,
                    'warehouse_external_id' => $stock->warehouse->external_id,
                    'warehouse_name' => $stock->warehouse->name,
                    'quantity' => $physical,
                    'reserved_quantity' => $reserved,
                    'cart_reserved_quantity' => $cart,
                    'available_quantity' => max(0, $physical - $reserved - $cart),
                ];
            })->values();

            $availability = $sources->get($product->id, collect());
            $backorder = (bool) $product->backorder;
            $availableToOrder = ($backorder && $stocks->isNotEmpty())
                || $availability->contains(fn ($row): bool => $backorder || $row->available_to_order);

            return [
                'id' => (int) $product->id,
                'parent_id' => $product->parent_product_id === null ? null : (int) $product->parent_product_id,
                'name' => (string) $product->name,
                'external_id' => $product->external_id,
                'sku' => $product->sku,
                'status' => $product->getRawOriginal('state'),
                'type' => $virtual ? 'bundle' : ($group ? 'group' : ($product->isVariant() ? 'variant' : 'simple')),
                'sold_only_in_bundle' => $product->isSoldOnlyInBundle(),
                'price' => $this->money($product->price),
                'original_price' => $this->money($product->original_price),
                'stock' => ! $hasOwnStock ? null : $stocks->sum('quantity'),
                'available_stock' => ! $hasOwnStock ? null : $stocks->sum('available_quantity'),
                'available_to_order' => ! $hasOwnStock ? null : $availableToOrder,
                'stocks' => $stocks->all(),
                'updated_at' => $product->updated_at?->toISOString(),
            ];
        })->all();
    }

    private function money(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, '.', '');
    }
}
