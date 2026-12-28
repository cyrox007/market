<?php

namespace App\Services\Inventory;

use Illuminate\Support\Facades\DB;

final class OneCOrderStockFence
{
    /** Call under the same warehouse-stock row locks and transaction as the order movement. */
    public function record(int $orderId, array $quote): void
    {
        $state = $quote['stock_state'] ?? null;
        if (! in_array($state, ['reserved', 'consumed', 'released'], true)) {
            return;
        }
        foreach ($this->pairs($quote) as [$warehouseId, $productId]) {
            $key = ['order_id' => $orderId, 'warehouse_id' => $warehouseId, 'product_id' => $productId];
            DB::table('onec_order_stock_fences')->insertOrIgnore([
                ...$key, ...$this->externalPair($warehouseId, $productId),
                'movement_state' => $state, 'recorded_at' => now(),
            ]);
            // Keep the original upstream identity even if a product code is edited later.
            DB::table('onec_order_stock_fences')->where($key)->update([
                'movement_state' => $state, 'recorded_at' => now(), 'confirmed_at' => null, 'confirmation_reference' => null,
            ]);
        }
    }

    /** The caller must take a current lock on the physical stock row before checking this. */
    public function pending(int $warehouseId, int $productId): bool
    {
        $pair = $this->externalPair($warehouseId, $productId);
        return DB::table('onec_order_stock_fences')->whereNull('confirmed_at')
            ->where(function ($query) use ($warehouseId, $productId, $pair): void {
                $query->where(fn ($local) => $local->where('warehouse_id', $warehouseId)->where('product_id', $productId));
                if ($pair['warehouse_external_id'] !== null && $pair['product_external_id'] !== null) {
                    $query->orWhere(fn ($external) => $external->where($pair));
                }
            })->lockForUpdate()->first(['id']) !== null;
    }

    public function externalPair(int $warehouseId, int $productId): array
    {
        $warehouse = DB::table('warehouses')->where('id', $warehouseId)->value('external_id');
        $product = DB::table('products')->where('id', $productId)->value('external_id');
        return ['warehouse_external_id' => filled($warehouse) ? (string) $warehouse : null,
            'product_external_id' => filled($product) ? (string) $product : null];
    }

    public function pairs(array $quote): array
    {
        $sources = ($quote['stock_mode'] ?? null) === 'multi' ? ($quote['warehouse_allocations'] ?? []) : [$quote];
        $pairs = [];
        foreach ($sources as $source) {
            if (($source['stock_mode'] ?? null) !== 'quantity' || (int) ($source['warehouse_id'] ?? 0) <= 0) {
                continue;
            }
            foreach ($source['items'] ?? [] as $item) {
                $quantity = (int) ($item['quantity'] ?? 0);
                if (empty($quote['demand_reservation'])) {
                    $quantity -= (int) ($item['preorder_quantity'] ?? 0);
                }
                $productId = (int) ($item['product_id'] ?? 0);
                if ($quantity > 0 && $productId > 0) {
                    $pairs[] = [(int) $source['warehouse_id'], $productId];
                }
            }
        }
        return $pairs;
    }
}
