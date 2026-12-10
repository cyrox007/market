<?php

namespace Tests\Feature\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Services\Product\SellableBundle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SoldOnlyInBundleTest extends TestCase
{
    private function kit(): array
    {
        $kit = Product::factory()->create(['name' => 'Шкаф-купе Гранд', 'is_variable' => true,
            'is_sellable_bundle' => true, 'price' => 0, 'stock' => 0]);
        $bodies = Product::factory()->create(['name' => 'Гранд корпус', 'is_variable' => true, 'sold_only_in_bundle' => true]);
        $doors = Product::factory()->create(['name' => 'Гранд фасад', 'is_variable' => true, 'sold_only_in_bundle' => true]);
        $kit->sellableBundleGroups()->attach([$bodies->id => ['sort_order' => 0], $doors->id => ['sort_order' => 1]]);
        $offer = Product::factory()->create(['name' => 'Гранд кашемир', 'parent_product_id' => $kit->id,
            'price' => 0, 'stock' => 0, 'sku' => 'KIT-CASHMERE']);
        $body = Product::factory()->create(['name' => 'Гранд корпус кашемир', 'parent_product_id' => $bodies->id,
            'price' => 23020, 'stock' => 5, 'sku' => '367370', 'external_id' => '367370']);
        $door = Product::factory()->create(['name' => 'Гранд фасад кашемир', 'parent_product_id' => $doors->id,
            'price' => 8740, 'stock' => 5, 'sku' => '367393', 'external_id' => '367393']);
        app(SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $bodies->id, 'product_id' => $body->id, 'quantity' => 1],
            ['group_id' => $doors->id, 'product_id' => $door->id, 'quantity' => 2],
        ]);
        return [$kit, $offer, $bodies, $body, $door];
    }

    public function test_flag_hides_part_card_and_its_offers_but_keeps_kit_price(): void
    {
        [$kit, $offer, $bodies, $body] = $this->kit();

        $ids = collect($this->getJson('/api/v1/products?per_page=100')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($offer->id, $ids);
        $this->assertNotContains($body->id, $ids);
        $this->getJson('/api/v1/products/'.$bodies->slug)->assertNotFound();
        $this->getJson('/api/v1/products/'.$body->slug)->assertNotFound();
        $this->getJson('/api/v1/products/'.$kit->slug)->assertOk();
        $this->assertEquals(40500, $offer->fresh()->price);
    }

    public function test_part_cannot_be_bought_separately_but_kit_can(): void
    {
        [, $offer, , $body, $door] = $this->kit();
        $warehouse = Warehouse::create(['name' => 'Main', 'is_active' => true]);
        $warehouse->productStocks()->create(['product_id' => $body->id, 'quantity' => 2]);
        $warehouse->productStocks()->create(['product_id' => $door->id, 'quantity' => 4]);

        $message = 'Товар «Гранд корпус кашемир» продаётся только в составе комплекта.';
        $this->postJson('/api/v1/cart', ['product_id' => $body->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['product_id' => $message]);
        $this->postJson('/api/v1/orders/one-click', ['product_id' => $body->id, 'quantity' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['product_id' => $message]);
        $this->postJson('/api/v1/cart', ['product_id' => $offer->id])->assertCreated();
    }

    public function test_direct_order_with_part_is_rejected(): void
    {
        Queue::fake();
        Http::fake(function ($request) {
            $region = ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область'];
            return Http::response([
                'target' => str_ends_with($request->url(), '/region48') ? $region
                    : ['kind' => 'building', 'externalId' => 'house', 'name' => '1'],
                'path' => [$region, ['kind' => 'locality', 'externalId' => 'lipetsk', 'name' => 'Липецк']],
                'label' => 'Липецк, тестовый дом 1',
            ]);
        });
        [, , , $body] = $this->kit();
        $warehouse = Warehouse::create(['name' => 'Main', 'is_active' => true]);
        $warehouse->productStocks()->create(['product_id' => $body->id, 'quantity' => 2]);
        $warehouse->deliveryProfiles()->create([
            'name' => 'Доставка', 'coverage_type' => 'locations',
            'directory_territories' => [['region_id' => 'region48']],
            'base_price' => 500, 'service_tariffs' => [],
        ]);
        PaymentMethod::create(['name' => 'Наличные', 'code' => 'cash',
            'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);

        $this->withHeader('Idempotency-Key', 'sold-only-in-bundle')->postJson('/api/v1/orders', [
            'items' => [['product_id' => $body->id, 'quantity' => 1]],
            'directory_external_id' => 'house', 'delivery_type' => 'delivery',
            'warehouse_id' => $warehouse->id, 'payment_method' => 'cash',
            'contact_name' => 'Покупатель', 'contact_phone' => '+79001234567',
            'contact_email' => 'part@example.test',
            'accept_offer' => true, 'accept_personal_data' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['items' => 'продаётся только в составе комплекта']);
    }
}
