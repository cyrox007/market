<?php

namespace Tests\Feature\Pricing;

use App\Models\Inventory\Warehouse;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Services\Order\CheckoutPriceIdentity;
use App\Services\Product\CartFulfillment;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Vanilo\Cart\Facades\Cart;

final class CheckoutPriceConfirmationTest extends TestCase
{
    private function scenario(): array
    {
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $id = basename(parse_url($request->url(), PHP_URL_PATH));
            $region = ['kind' => 'region', 'externalId' => 'checkout-test-region', 'name' => 'Тестовая область'];
            if ($request->method() !== 'GET' || ! in_array($id, ['checkout-test-region', 'checkout-test-house'], true)) {
                throw new \RuntimeException('Unexpected request in synthetic checkout test');
            }
            $target = $id === 'checkout-test-region' ? $region : ['kind' => 'building', 'externalId' => $id, 'name' => '1'];
            return Http::response(['target' => $target, 'path' => [$region, ['kind' => 'locality', 'externalId' => 'test-city', 'name' => 'Тестовый город']], 'label' => 'Тестовый адрес']);
        });
        $product = Product::factory()->create(['name' => 'Synthetic item', 'price' => 1500, 'stock' => 10]);
        $warehouse = Warehouse::create(['name' => 'Synthetic warehouse', 'is_active' => true]);
        $stock = $warehouse->productStocks()->create(['product_id' => $product->id, 'quantity' => 10]);
        $profile = $warehouse->deliveryProfiles()->create(['name' => 'Synthetic delivery', 'coverage_type' => 'locations', 'directory_territories' => [['region_id' => 'checkout-test-region']], 'base_price' => 3100, 'service_tariffs' => []]);
        PaymentMethod::updateOrCreate(['code' => 'cash'], ['name' => 'Synthetic cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        $body = ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'directory_external_id' => 'checkout-test-house', 'delivery_type' => 'delivery', 'warehouse_id' => $warehouse->id,
            'payment_method' => 'cash', 'contact_name' => 'Тест', 'contact_phone' => '+79001234567', 'contact_email' => 'test@example.test', 'accept_offer' => true, 'accept_personal_data' => true];
        return [$product, $warehouse, $stock, $profile, $body];
    }

    private function activate(Product $product): PrivatePriceLink
    {
        $offer = PrivatePriceLink::create(['name' => 'Synthetic private offer', 'product_id' => $product->id, 'price' => 1000, 'expires_at' => now()->addDay()]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $offer->rotateToken()])->assertOk();
        $this->withHeader('X-Private-Price-Context', (string) $offer->id);
        return $offer;
    }

    private function atOrderTransaction(callable $change): object
    {
        $state = (object) ['armed' => true, 'hit' => false];
        $depth = DB::transactionLevel();
        app('events')->listen(TransactionBeginning::class, function (TransactionBeginning $event) use ($change, $state, $depth): void {
            // Test outer transaction, checkout idempotency transaction, then the order savepoint.
            if ($state->armed && $event->connection === DB::connection() && $event->connection->transactionLevel() === $depth + 2) {
                $state->armed = false;
                $state->hit = true;
                $change();
            }
        });
        return $state;
    }

    private function assertOrderNotCreated($stock): void
    {
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('checkout_attempts', 0);
        $this->assertDatabaseCount('staff_notification_events', 0);
        $this->assertEquals(0, $stock->fresh()->reserved_quantity);
    }

    public function test_cart_and_quote_publish_matching_composition_signature_and_detect_equal_total_replacement_and_empty(): void
    {
        [$product, $warehouse, , , $body] = $this->scenario();
        $other = Product::factory()->create(['name' => 'Synthetic replacement', 'price' => 1500, 'stock' => 10]);
        $warehouse->productStocks()->create(['product_id' => $other->id, 'quantity' => 10]);
        $one = $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'quantity' => 1])->assertCreated()->json('item.id');
        $cart = $this->getJson('/api/v1/cart')->assertOk();
        unset($body['items']);
        $quote = $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('cart_composition_signature', $cart->json('cart_composition_signature'))->assertJsonPath('priced_cart_items.0.id', $one)->assertJsonPath('priced_cart_items.0.product_id', $product->id)->assertJsonPath('priced_cart_items.0.private_offer_id', null);
        $old = $quote->json('cart_composition_signature');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $old);
        $product->update(['price' => 1600]);
        $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('cart_composition_signature', $old)->assertJsonPath('subtotal', 1600);
        $product->update(['price' => 1500]);
        $two = $this->postJson('/api/v1/cart', ['product_id' => $other->id, 'quantity' => 1])->assertCreated()->json('item.id');
        $added = $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonCount(2, 'priced_cart_items');
        $this->assertNotSame($old, $added->json('cart_composition_signature'));
        $this->deleteJson('/api/v1/cart/'.$one)->assertOk();
        $replaced = $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal', 1500)->assertJsonPath('priced_cart_items.0.id', $two);
        $this->assertNotSame($old, $replaced->json('cart_composition_signature'));
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('cart_composition_signature', $replaced->json('cart_composition_signature'));
        $this->deleteJson('/api/v1/cart/'.$two)->assertOk();
        $this->postJson('/api/v1/shipping/quote', $body)->assertUnprocessable()->assertJsonPath('priced_cart_items', [])->assertJsonPath('subtotal', 0);
    }

    public function test_cart_composition_identity_ignores_kopeck_split_but_detects_offer_and_component_changes(): void
    {
        $identity = app(CheckoutPriceIdentity::class);
        $line = ['cart_item_id' => 7, 'product_id' => 10, 'quantity' => 2, 'price' => 100,
            'pricing_snapshot' => ['private_offer_id' => 4, 'bundle' => ['bundle_id' => 1, 'primary_sku_id' => 2, 'bundle_quantity' => 2]]];
        $sig = $identity->compositionSignature([$line]);
        $split = [[...$line, 'quantity' => 1], [...$line, 'quantity' => 1, 'price' => 101]];
        $this->assertSame($sig, $identity->compositionSignature(array_reverse($split)));
        $this->assertNotSame($sig, $identity->compositionSignature([[...$line, 'product_id' => 11]]));
        $this->assertNotSame($sig, $identity->compositionSignature([[...$line, 'quantity' => 3]]));
        $this->assertNotSame($sig, $identity->compositionSignature([[...$line, 'expired_offer' => true]]));
        $this->assertNotSame($sig, $identity->compositionSignature([[...$line, 'pricing_snapshot' => [...$line['pricing_snapshot'], 'private_offer_id' => 5]]]));
    }

    public function test_line_identity_is_order_independent_but_detects_equal_total_reallocation_and_offer_expiry(): void
    {
        $identity = app(CheckoutPriceIdentity::class);
        $one = ['product_id' => 1, 'quantity' => 2, 'price' => 100, 'cart_item_id' => 11, 'expired_offer' => false, 'pricing_snapshot' => ['private_offer_id' => 9, 'ordinary_price' => 500, 'calculated_at' => 'first']];
        $two = ['product_id' => 2, 'quantity' => 1, 'price' => 300, 'cart_item_id' => 12, 'expired_offer' => false, 'pricing_snapshot' => []];
        $original = $identity->signature([$one, $two]);
        $this->assertSame($original, $identity->signature([$two, [...$one, 'pricing_snapshot' => ['calculated_at' => 'second', 'private_offer_id' => 9, 'ordinary_price' => 250]]]));
        $reallocated = [[...$one, 'price' => 200], [...$two, 'price' => 100]];
        $this->assertSame($identity->subtotal([$one, $two]), $identity->subtotal($reallocated));
        $this->assertNotSame($original, $identity->signature($reallocated));
        $this->assertNotSame($original, $identity->signature([[...$one, 'expired_offer' => true], $two]));
        $this->assertNotSame($original, $identity->signature([[...$one, 'cart_item_id' => 13], $two]));
    }

    public function test_1c_base_price_refresh_reconfirms_ordinary_checkout_and_not_private_offer(): void
    {
        [$product, $warehouse, $stock, , $body] = $this->scenario();
        $product->update(['external_id'=>'synthetic-1c-checkout','original_price'=>1650]);
        $warehouse->update(['external_id'=>'synthetic-warehouse']);
        $before = $this->postJson('/api/v1/shipping/quote', $body)->assertOk()->assertJsonPath('subtotal',1500);
        $applied = app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class)->execute(
            $product,[['stockId'=>'synthetic-warehouse','count'=>10]],'synthetic-1c-checkout','1800.00',true
        );
        $this->assertSame('changed',$applied['price_result']);
        $this->assertEquals(1650,$product->fresh()->original_price);
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal'=>1500,'expected_pricing_signature'=>$before->json('pricing_signature')])
            ->assertConflict()->assertJsonPath('code','price_changed')->assertJsonPath('subtotal',1800);
        $this->assertOrderNotCreated($stock);
        $offer=$this->activate($product);
        $this->postJson('/api/v1/shipping/quote',$body)->assertOk()->assertJsonPath('subtotal',1000);
        $this->assertEquals(1000,$offer->fresh()->price);
    }

    public function test_expired_offer_between_precheck_and_order_savepoint_is_409_for_direct_single_sku(): void
    {
        [$product, , $stock, , $body] = $this->scenario();
        $offer = $this->activate($product);
        $identity = app(CheckoutPriceIdentity::class);
        $old = $identity->signature([['product_id' => $product->id, 'quantity' => 1, 'price' => 1000, 'pricing_snapshot' => ['private_offer_id' => $offer->id], 'expired_offer' => false]]);
        $barrier = $this->atOrderTransaction(fn () => DB::table('private_price_links')->where('id', $offer->id)->update(['is_active' => false]));
        $response = $this->withHeader('Idempotency-Key', 'r01-transaction-price-retry')->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1000, 'expected_pricing_signature' => $old])
            ->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1500);
        $this->assertTrue($barrier->hit);
        $this->assertNotSame($old, $response->json('pricing_signature'));
        $this->assertOrderNotCreated($stock);
        // The deterministic in-transaction edit was rolled back together with checkout.
        $offer->update(['is_active' => false]);
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1500, 'expected_pricing_signature' => $response->json('pricing_signature')])
            ->assertCreated()->assertJsonPath('order.subtotal', 1500);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_legacy_offer_conversion_rejects_old_direct_quote_even_at_same_price(): void
    {
        [$product, $warehouse, $stock, , $body] = $this->scenario();
        $offer = $this->activate($product);
        $product->update(['price' => 1000]);
        $other = Product::factory()->create(['name' => 'Второй товар', 'price' => 1000, 'stock' => 10]);
        $warehouse->productStocks()->create(['product_id' => $other->id, 'quantity' => 10]);
        $old = $this->postJson('/api/v1/orders/one-click', ['product_id' => $product->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('subtotal', 1000)->json('pricing_signature');
        // The manager form atomically switches the existing offer to prepared rows.
        $service = app(\App\Services\Order\PreparedOfferCheckout::class);
        DB::transaction(function () use ($offer, $product, $other, $service): void {
            $locked = PrivatePriceLink::query()->whereKey($offer->id)->lockForUpdate()->firstOrFail();
            $rows = $service->managerRows([
                ['product_id'=>$product->id,'price'=>1000,'quantity'=>1],
                ['product_id'=>$other->id,'price'=>800,'quantity'=>1],
            ]);
            $locked->update(['is_prepared'=>true]);
            $service->syncManagerRows($locked, $rows);
        });
        $response = $this->postJson('/api/v1/orders', $body + ['expected_subtotal'=>1000, 'expected_pricing_signature'=>$old])
            ->assertConflict()->assertJsonPath('code','price_changed')->assertJsonPath('subtotal',1000);
        $this->assertNotSame($old,$response->json('pricing_signature'));
        $this->assertOrderNotCreated($stock);
    }

    public function test_ordinary_direct_price_change_in_transaction_returns_409_and_rolls_back(): void
    {
        [$product, , $stock, , $body] = $this->scenario();
        $prepare = $this->postJson('/api/v1/orders/one-click', ['product_id' => $product->id, 'quantity' => 1])
            ->assertOk()->assertJsonPath('subtotal', 1500);
        $barrier = $this->atOrderTransaction(fn () => DB::table('products')->where('id', $product->id)->update(['price' => 1800]));
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1500,
            'expected_pricing_signature' => $prepare->json('pricing_signature')])
            ->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1800);
        $this->assertTrue($barrier->hit);
        $this->assertOrderNotCreated($stock);
        $this->assertEquals(1500, $product->fresh()->price);
    }

    public function test_bundle_price_change_in_transaction_rejects_order_and_returns_total(): void
    {
        [$root, $warehouse, $stock, , $body] = $this->scenario();
        $root->update(['is_sellable_bundle' => true]);
        $part = Product::factory()->create(['name' => 'Synthetic part', 'price' => 500, 'stock' => 10]);
        $root->sellableBundleComponents()->attach($part->id, ['sort_order' => 1, 'quantity' => 1]);
        $warehouse->productStocks()->create(['product_id' => $part->id, 'quantity' => 10]);
        $offer = $this->activate($root);
        $body['items'] = [['product_id' => $root->id, 'quantity' => 1], ['product_id' => $part->id, 'quantity' => 1]];
        $body += ['bundle_id' => $root->id, 'bundle_quantity' => 1];
        $barrier = $this->atOrderTransaction(fn () => DB::table('private_price_links')->where('id', $offer->id)->update(['price' => 1200]));
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1000])->assertConflict()->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1200);
        $this->assertTrue($barrier->hit);
        $this->assertOrderNotCreated($stock);
    }

    public function test_cart_stale_signature_with_same_subtotal_and_changed_lines_is_409(): void
    {
        [$product, $warehouse, $stock, , $body] = $this->scenario();
        $other = Product::factory()->create(['price' => 2500, 'stock' => 10]);
        $warehouse->productStocks()->create(['product_id' => $other->id, 'quantity' => 10]);
        $this->postJson('/api/v1/cart', ['product_id' => $product->id, 'quantity' => 1])->assertCreated();
        $this->postJson('/api/v1/cart', ['product_id' => $other->id, 'quantity' => 1])->assertCreated();
        $old = app(CheckoutPriceIdentity::class)->signature(app(CartFulfillment::class)->pricedItems(Cart::getItems(), null));
        $product->update(['price' => 1600]);
        $other->update(['price' => 2400]);
        unset($body['items']);
        $response = $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 4000, 'expected_pricing_signature' => $old])->assertConflict()
            ->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 4000);
        $this->assertNotSame($old, $response->json('pricing_signature'));
        $this->assertOrderNotCreated($stock);
        $this->assertDatabaseCount('cart_items', 2);
    }

    public function test_fulfillment_cost_is_confirmed_and_changed_profile_in_transaction_is_409(): void
    {
        [, , $stock, $profile, $body] = $this->scenario();
        $profile->update(['base_price' => 3500]);
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1500, 'expected_fulfillment_cost' => 3100])->assertConflict()
            ->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1500)->assertJsonPath('fulfillment_cost', 3500);
        $this->assertOrderNotCreated($stock);
        $barrier = $this->atOrderTransaction(fn () => DB::table('warehouse_delivery_profiles')->where('id', $profile->id)->update(['base_price' => 4000]));
        $response = $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1500, 'expected_fulfillment_cost' => 3500])->assertConflict()
            ->assertJsonPath('code', 'price_changed')->assertJsonPath('subtotal', 1500);
        $this->assertTrue($barrier->hit);
        $response->assertJsonMissingPath('fulfillment_cost');
        $this->assertOrderNotCreated($stock);
    }
}
