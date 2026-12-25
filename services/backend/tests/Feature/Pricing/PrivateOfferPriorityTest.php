<?php

namespace Tests\Feature\Pricing;

use App\Models\Inventory\Warehouse;
use App\Models\Pricing\PricingCustomerGroup;
use App\Models\Pricing\PricingRule;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrivateOfferPriorityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function offer(Product $sku, float $price): PrivatePriceLink
    {
        $link = PrivatePriceLink::create(['name' => 'Synthetic exact price', 'product_id' => $sku->id,
            'price' => $price, 'expires_at' => now()->addDay()]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk();
        $this->withHeader('X-Private-Price-Context', (string) $link->id);
        return $link;
    }

    private function rule(array $attributes): PricingRule
    {
        return PricingRule::create($attributes + ['name' => 'Synthetic price rule', 'is_active' => true,
            'target_type' => 'all', 'audience_type' => 'all', 'adjustment_type' => 'fixed_price', 'priority' => 10]);
    }

    public static function exactPriceCases(): iterable
    {
        yield 'private below ordinary promo' => [22000, 16130];
        yield 'private above lower promo' => [14000, 16130];
        yield 'private below public markup' => [29000, 16130];
        yield 'private above unmodified ordinary price' => [null, 27000];
    }

    #[DataProvider('exactPriceCases')]
    public function test_single_sku_uses_manager_price_in_detail_catalog_filters_and_direct_checkout(?int $ordinaryRule, int $managerPrice): void
    {
        $sku = Product::factory()->create(['name' => 'P1 exact offer fixture', 'price' => 25840, 'stock' => 10, 'original_price' => null]);
        if ($ordinaryRule !== null) {
            $this->rule(['target_type' => 'products', 'product_ids' => [$sku->id], 'amount' => $ordinaryRule]);
        }
        $ordinary = $ordinaryRule ?? 25840;
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', $ordinary);
        $this->offer($sku, $managerPrice);
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', $managerPrice)
            ->assertJsonPath('product.old_price', null);
        // SQL catalogue price filters must use exactly the same manager price as the detail.
        $list = $this->getJson('/api/v1/products?price_min='.($managerPrice - 1).'&price_max='.($managerPrice + 1))->assertOk();
        $item = collect($list->json('data'))->firstWhere('id', $sku->id);
        $this->assertNotNull($item);
        $this->assertEquals($managerPrice, $item['price']);
        $list = $this->getJson('/api/v1/products?price_max='.($managerPrice - 1))->assertOk();
        $this->assertNotContains($sku->id, collect($list->json('data'))->pluck('id')->all());
        $this->postJson('/api/v1/orders/one-click', ['product_id' => $sku->id, 'quantity' => 3])
            ->assertOk()->assertJsonPath('unit_price', $managerPrice)->assertJsonPath('subtotal', $managerPrice * 3);
        $this->withHeader('X-Private-Price-Context', '');
        $this->getJson('/api/v1/products/'.$sku->slug)->assertOk()->assertJsonPath('product.price', $ordinary);
        $this->assertEquals(25840, $sku->fresh()->price);
    }

    public function test_category_customer_group_and_region_rules_do_not_override_exact_private_price_and_resume_after_revoke(): void
    {
        $sku = Product::factory()->create(['price' => 25840, 'stock' => 10]);
        $category = Category::factory()->create();
        $sku->taxons()->attach($category);
        $customer = User::factory()->create();
        $group = PricingCustomerGroup::create(['name' => 'Synthetic buyers', 'user_ids' => [$customer->id]]);
        $orel = ShippingLocation::factory()->create(['name' => 'Орёл', 'type' => 'locality', 'is_active' => true]);
        $other = ShippingLocation::factory()->create(['name' => 'Другой город', 'type' => 'locality', 'is_active' => true]);
        $this->rule(['target_type' => 'all', 'amount' => 29000, 'priority' => 1]);
        $this->rule(['target_type' => 'categories', 'category_ids' => [$category->id], 'amount' => 22000, 'priority' => 2]);
        $this->rule(['target_type' => 'products', 'product_ids' => [$sku->id], 'amount' => 14000, 'priority' => 3,
            'audience_type' => 'groups', 'customer_group_ids' => [$group->id], 'location_ids' => [$orel->id]]);
        $this->actingAs($customer)->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 14000);
        $this->actingAs($customer)->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$other->id)->assertOk()->assertJsonPath('product.price', 22000);
        $this->actingAs($customer);
        $link = $this->offer($sku, 16130);
        $this->actingAs($customer)->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 16130);
        $this->actingAs($customer)->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$other->id)->assertOk()->assertJsonPath('product.price', 16130);
        $this->actingAs($customer)->postJson('/api/v1/orders/one-click', ['product_id' => $sku->id, 'quantity' => 2, 'region_id' => $orel->id])
            ->assertOk()->assertJsonPath('subtotal', 32260);
        $link->update(['is_active' => false]);
        $this->actingAs($customer)->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$orel->id)->assertOk()->assertJsonPath('product.price', 14000);
        $this->actingAs($customer)->getJson('/api/v1/products/'.$sku->slug.'?region_id='.$other->id)->assertOk()->assertJsonPath('product.price', 22000);
    }

    public function test_same_sku_private_and_ordinary_cart_rows_and_another_promotional_sku_price_independently(): void
    {
        $sku = Product::factory()->create(['price' => 25840, 'stock' => 10, 'original_price' => null]);
        $other = Product::factory()->create(['price' => 5000, 'stock' => 10, 'original_price' => null]);
        $warehouse = Warehouse::create(['name' => 'Synthetic stock', 'is_active' => true]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => 10]);
        $warehouse->productStocks()->create(['product_id' => $other->id, 'quantity' => 10]);
        $this->rule(['target_type' => 'products', 'product_ids' => [$sku->id], 'amount' => 14000]);
        $this->rule(['target_type' => 'products', 'product_ids' => [$other->id], 'amount' => 4000]);
        $link = $this->offer($sku, 16130);
        $private = $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 2])->assertCreated()
            ->assertJsonPath('item.price', 16130)->assertJsonPath('item.total', 32260)->assertJsonPath('item.discount_amount', 0);
        // Same private-link context does not affect a different SKU.
        $otherRow = $this->postJson('/api/v1/cart', ['product_id' => $other->id, 'quantity' => 1])->assertCreated()
            ->assertJsonPath('item.price', 4000)->assertJsonPath('item.discount_amount', 1000);
        $this->withHeader('X-Private-Price-Context', '');
        $ordinary = $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 1])->assertCreated()
            ->assertJsonPath('item.price', 14000)->assertJsonPath('item.discount_amount', 11840);
        $this->assertNotSame($private->json('item.id'), $ordinary->json('item.id'));
        $cart = $this->getJson('/api/v1/cart')->assertOk()->assertJsonCount(3, 'items')
            ->assertJsonPath('subtotal', 50260)->assertJsonPath('discount_total', 12840);
        $rows = collect($cart->json('items'))->keyBy('id');
        $this->assertEquals(32260, $rows[$private->json('item.id')]['total']);
        $this->assertEquals(14000, $rows[$ordinary->json('item.id')]['total']);
        $this->assertEquals(4000, $rows[$otherRow->json('item.id')]['total']);
        $this->assertDatabaseHas('cart_stock_reservations', ['product_id' => $sku->id, 'quantity' => 3]);
        $this->assertDatabaseHas('cart_stock_reservations', ['product_id' => $other->id, 'quantity' => 1]);
        $link->update(['is_active' => false]);
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('subtotal', 46000);
    }
}
