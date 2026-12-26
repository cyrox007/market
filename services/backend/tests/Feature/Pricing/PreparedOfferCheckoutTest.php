<?php

namespace Tests\Feature\Pricing;

use App\Actions\Integration\Integration1C\BuildOrderSyncPayloadAction;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Pricing\PricingRule;
use App\Models\Product\Product;
use App\Services\Order\PreparedOfferCheckout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PreparedOfferCheckoutTest extends TestCase
{
    private function fixture(bool $kit=false): array
    {
        Http::preventStrayRequests(); Queue::fake(); Mail::fake();
        config(['address_directory.base_url'=>'https://address-fixture.invalid','services.integration_1c.enabled'=>false]);
        Http::fake(['https://address-fixture.invalid/*'=>function($request){
            $region=['kind'=>'region','externalId'=>'region48','name'=>'Липецкая область'];
            return Http::response(['target'=>str_ends_with($request->url(),'/region48')?$region:['kind'=>'building','externalId'=>'house','name'=>'1','latitude'=>52.6,'longitude'=>39.6,'coordinatePrecision'=>'building'],
                'path'=>[$region,['kind'=>'locality','externalId'=>'lipetsk','name'=>'Липецк']],'label'=>'Тестовый дом 1']);
        }]);
        $a=Product::factory()->create(['name'=>'Тестовый шкаф','sku'=>'PREPARED-A','external_id'=>'fixture-a','price'=>19890,'stock'=>10,'is_variable'=>false,'backorder'=>false,'is_sellable_bundle'=>$kit]);
        $b=Product::factory()->create(['name'=>'Тестовый стол','sku'=>'PREPARED-B','external_id'=>'fixture-b','price'=>9000,'stock'=>10,'is_variable'=>false,'backorder'=>false]);
        $warehouse=Warehouse::create(['name'=>'Тестовый склад','is_active'=>true,'stock_mode'=>'quantity','source_type'=>'physical','address'=>'Тестовый адрес','latitude'=>52.6,'longitude'=>39.6,'pickup_enabled'=>true,'address_snapshot'=>['path'=>[['kind'=>'region','externalId'=>'region48']]]]);
        foreach([$a,$b] as $sku) $warehouse->productStocks()->create(['product_id'=>$sku->id,'quantity'=>10]);
        if($kit){
            $parent=Product::factory()->create(['name'=>'Родитель тестового стола','is_variable'=>true,'price'=>0]);
            $b->update(['parent_product_id'=>$parent->id]);
            $c=Product::factory()->create(['name'=>'Тестовая деталь','sku'=>'PREPARED-C','external_id'=>'fixture-c','price'=>5950,'is_variable'=>false,'stock'=>10,'backorder'=>false]);
            $a->sellableBundleComponents()->attach($c->id,['quantity'=>2,'sort_order'=>1]);
            $warehouse->productStocks()->create(['product_id'=>$c->id,'quantity'=>10]);
        }
        $warehouse->deliveryProfiles()->create(['name'=>'Тестовый тариф','coverage_type'=>'locations','directory_territories'=>[['region_id'=>'region48']],'base_price'=>3100,'service_tariffs'=>[]]);
        PaymentMethod::create(['name'=>'Наличные','code'=>'cash','gateway'=>'manual','is_active'=>true,'is_enabled'=>true]);
        $offer=PrivatePriceLink::create(['name'=>'Тестовое предложение','is_prepared'=>true,'product_id'=>$a->id,'price'=>16130,'expires_at'=>now()->addDay()]);
        $rows=app(PreparedOfferCheckout::class)->managerRows([
            ['product_id'=>$a->id,'price'=>$kit?16130.01:16130,'quantity'=>$kit?2:1],['product_id'=>$b->id,'price'=>7500,'quantity'=>1],
        ]);
        app(PreparedOfferCheckout::class)->syncManagerRows($offer,$rows);
        $token=$offer->rotateToken();
        return [$offer,$a,$b,$warehouse,$token];
    }

    private function prepare(PrivatePriceLink $offer)
    {
        return $this->postJson('/api/v1/orders/one-click',['prepared_offer_id'=>$offer->id]);
    }

    private function orderBody(PrivatePriceLink $offer,Warehouse $w,array $prepared): array
    {
        return ['prepared_offer_id'=>$offer->id,'directory_external_id'=>'house','delivery_type'=>'delivery','warehouse_id'=>$w->id,
            'payment_method'=>'cash','contact_name'=>'Тестовый покупатель','contact_phone'=>'+79001234567','contact_email'=>'prepared@example.test',
            'accept_offer'=>true,'accept_personal_data'=>true,'expected_subtotal'=>$prepared['subtotal'],'expected_pricing_signature'=>$prepared['pricing_signature'],'expected_fulfillment_cost'=>3100];
    }

    public function test_two_items_offer_uses_exact_prices_and_preserves_ordinary_cart_and_reservation(): void
    {
        [$offer,$a,$b,$w,$token]=$this->fixture();
        PricingRule::create(['name'=>'Обычная скидка','target_type'=>'products','product_ids'=>[$a->id],'audience_type'=>'guests','is_active'=>true,'adjustment_type'=>'fixed_price','amount'=>1000,'priority'=>10]);
        $this->postJson('/api/v1/cart',['product_id'=>$a->id,'quantity'=>1])->assertCreated();
        $before=DB::table('cart_stock_reservations')->get()->toArray();
        $this->prepare($offer)->assertNotFound();
        $this->postJson('/api/v1/private-offers/activate',['token'=>$token])->assertOk()->assertJsonPath('mode','prepared_offer_checkout');
        $this->getJson('/api/v1/private-offers/current')->assertOk()->assertJsonCount(0,'offers');
        $p=$this->prepare($offer)->assertOk()->assertJsonPath('subtotal',23630)->assertJsonCount(2,'offer_items')->json();
        $this->getJson('/api/v1/products/'.$a->slug)->assertOk()->assertJsonPath('product.price',1000);
        $this->postJson('/api/v1/shipping/quote',['prepared_offer_id'=>$offer->id,'directory_external_id'=>'house','warehouse_id'=>$w->id])->assertOk()->assertJsonPath('subtotal',23630)->assertJsonPath('selected.total_fulfillment_cost',3100);
        $body=$this->orderBody($offer,$w,$p);
        $this->postJson('/api/v1/orders',$body+['items'=>[['product_id'=>$a->id,'quantity'=>1]]])->assertUnprocessable();
        $this->assertDatabaseCount('orders',0);
        $key='prepared-order-fixture-001';
        $created=$this->withHeader('Idempotency-Key',$key)->postJson('/api/v1/orders',$body)->assertCreated();
        $this->postJson('/api/v1/orders',$body)->assertCreated()->assertHeader('Idempotency-Replayed','true');
        $order=Order::findOrFail($created->json('order.id'));
        $this->assertEquals(23630,$order->subtotal);$this->assertEquals(26730,$order->total);
        $this->assertEquals(23630,$order->items->sum('total'));
        $this->assertDatabaseCount('orders',1);
        $this->assertEquals($before,DB::table('cart_stock_reservations')->get()->toArray());
        $this->getJson('/api/v1/cart')->assertOk()->assertJsonPath('items.0.product_id',$a->id)->assertJsonPath('items.0.price',1000);
        $payload=app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(2363000,array_sum(array_map(fn($line)=>(int)round($line['promoPrice']*100)*$line['quantity'],$payload['products'])));
    }

    public function test_edit_revoke_and_missing_stock_fail_closed_with_no_partial_order(): void
    {
        [$offer,$a,$b,$w,$token]=$this->fixture();
        $this->postJson('/api/v1/private-offers/activate',['token'=>$token])->assertOk();
        $p=$this->prepare($offer)->assertOk()->json();
        $offer->items()->where('product_id',$a->id)->update(['price'=>16000]);
        $offer->items()->where('product_id',$b->id)->update(['price'=>7630]); // unchanged overall total
        $this->postJson('/api/v1/orders',$this->orderBody($offer,$w,$p))->assertConflict()->assertJsonPath('code','price_changed');
        $fresh=$this->prepare($offer)->assertOk()->assertJsonPath('subtotal',23630)->json();
        $this->assertNotSame($p['pricing_signature'],$fresh['pricing_signature']);
        $w->productStocks()->where('product_id',$b->id)->update(['quantity'=>0]);
        $this->prepare($offer)->assertUnprocessable();
        $this->postJson('/api/v1/orders',$this->orderBody($offer,$w,$fresh))->assertUnprocessable();
        $offer->update(['is_active'=>false]);
        $this->prepare($offer)->assertNotFound();
        $this->postJson('/api/v1/orders',$this->orderBody($offer,$w,$fresh))->assertNotFound();
        $this->assertDatabaseCount('orders',0);
    }

    public function test_bundle_quantity_and_second_sku_use_existing_exact_allocation(): void
    {
        [$offer,$a,$b,$w,$token]=$this->fixture(true);
        $this->postJson('/api/v1/private-offers/activate',['token'=>$token])->assertOk();
        $p=$this->prepare($offer)->assertOk()->assertJsonPath('subtotal',39760.02)->assertJsonCount(2,'offer_items')->json();
        $created=$this->postJson('/api/v1/orders',$this->orderBody($offer,$w,$p))->assertCreated();
        $order=Order::findOrFail($created->json('order.id'));
        $this->assertSame(3976002,$order->items->sum(fn($line)=>(int)round($line->total*100)));
        $receipt=app(\App\Services\Fiscalization\ReceiptPayload::class)->snapshot($order);
        $this->assertSame(4286002,array_sum(array_column($receipt['lines'],'total')));
        $this->assertEquals(32260.02,$order->bundle_snapshot['bundles'][0]['subtotal']);
        $this->assertEquals(2,$order->items->where('product_id',$a->id)->sum('quantity'));
        $payload=app(BuildOrderSyncPayloadAction::class)->execute($order);
        $this->assertSame(3976002,array_sum(array_map(fn($row)=>(int)round($row['promoPrice']*100)*$row['quantity'],$payload['products'])));
    }
    public function test_pickup_and_two_offer_contexts_do_not_mix(): void
    {
        [$offer,$a,$b,$w,$token]=$this->fixture();
        $other=PrivatePriceLink::create(['name'=>'Второе предложение','is_prepared'=>true,'product_id'=>$a->id,'price'=>12000,'expires_at'=>now()->addDay()]);
        $service=app(PreparedOfferCheckout::class);
        $service->syncManagerRows($other,$service->managerRows([['product_id'=>$a->id,'price'=>12000,'quantity'=>2]]));
        $this->postJson('/api/v1/private-offers/activate',['token'=>$token])->assertOk();
        $this->postJson('/api/v1/private-offers/activate',['token'=>$other->rotateToken()])->assertOk();
        $this->prepare($other)->assertOk()->assertJsonPath('subtotal',24000)->assertJsonCount(1,'offer_items');
        $p=$this->prepare($offer)->assertOk()->assertJsonPath('subtotal',23630)->json();
        $pickup=$this->postJson('/api/v1/shipping/pickup-options',['prepared_offer_id'=>$offer->id,'directory_external_id'=>'house'])->assertOk()->assertJsonPath('prepared_offer.pricing_signature',$p['pricing_signature']);
        $this->assertNotEmpty($pickup->json('pickup'));
        $this->withSession(['private_prepared_offer_grants'=>[]]);$this->prepare($offer)->assertNotFound();
        $this->postJson('/api/v1/private-offers/activate',['token'=>$token])->assertOk();
        $body=array_replace($this->orderBody($offer,$w,$p),['delivery_type'=>'pickup','expected_fulfillment_cost'=>0,'pickup_directory_external_id'=>'house']);unset($body['directory_external_id']);
        $created=$this->postJson('/api/v1/orders',$body)->assertCreated();
        $order=Order::findOrFail($created->json('order.id'));
        $this->assertEquals(23630,$order->total);$this->assertEquals(0,$order->delivery_cost);
    }

}
