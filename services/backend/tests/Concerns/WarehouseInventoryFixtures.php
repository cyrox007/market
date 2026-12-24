<?php

namespace Tests\Concerns;

use App\Models\Inventory\Warehouse;
use App\Models\Product\Product;
use App\Services\Shipping\WarehousePickup;

/** Explicit warehouse inventory for tests of cart/auth/pricing, not a production fallback. */
trait WarehouseInventoryFixtures
{
    protected Warehouse $inventoryWarehouse;

    protected function configureWarehouseInventoryFixtures(): void
    {
        $this->inventoryWarehouse = Warehouse::create(['address_snapshot' => ['path' => [['kind' => 'region', 'externalId' => 'region48']]], 'name' => 'Test inventory', 'address' => 'Test pickup address', 'latitude' => 52.6, 'longitude' => 39.6, 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true, 'pickup_enabled' => true]);
        $this->partialMock(WarehousePickup::class)->shouldReceive('customerPoint')->andReturn(['latitude' => 52.6, 'longitude' => 39.6]);
        Product::created(function (Product $product): void {
            $quantity = $product->getAttributes()['stock'] ?? 100;
            $this->inventoryWarehouse->productStocks()->create(['product_id' => $product->id, 'quantity' => $quantity]);
            if ($product->backorder) {
                $supplier = Warehouse::firstOrCreate(['name' => 'Test supplier'], ['source_type' => 'supplier', 'stock_mode' => 'availability', 'is_active' => true]);
                $supplier->productAvailabilities()->create(['product_id' => $product->id, 'available_to_order' => true]);
            }
        });
    }
}
