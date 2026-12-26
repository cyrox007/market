<?php

namespace Tests\Manual;

use App\Models\Inventory\Warehouse;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use App\Services\Order\PreparedOfferCheckout;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/** A real concurrent manager edit after the buyer has established an InnoDB consistent read. */
final class PreparedOfferRaceMysqlTest extends TestCase
{
    public function test_equal_sum_manager_edit_between_precheck_and_order_lock_requires_confirmation(): void
    {
        $reader=DB::connection();
        if (getenv('CI')!=='true'||!app()->environment('testing')||$reader->getDriverName()!=='mysql'||$reader->getDatabaseName()!=='activity_audit_ci'
            ||(string)$reader->getConfig('host')!=='127.0.0.1'||$reader->transactionLevel()!==0||!empty($reader->getConfig('url'))) {
            throw new \RuntimeException('Expected freshly migrated isolated MySQL CI checkout race profile.');
        }
        $this->assertSame('REPEATABLE-READ', strtoupper((string) DB::selectOne('SELECT @@transaction_isolation AS isolation_level')->isolation_level));
        $this->assertDatabaseCount('orders',0);
        Queue::fake(); Mail::fake(); Http::preventStrayRequests();
        config(['address_directory.base_url'=>'https://prepared-race.invalid','services.integration_1c.enabled'=>false]);
        Http::fake(['https://prepared-race.invalid/*'=>function($request){
            $region=['kind'=>'region','externalId'=>'race48','name'=>'Тестовая область'];
            return Http::response(['target'=>str_ends_with($request->url(),'/race48')?$region:['kind'=>'building','externalId'=>'race-house','name'=>'1'],
                'path'=>[$region,['kind'=>'locality','externalId'=>'race-city','name'=>'Тестовый город']],'label'=>'Тестовый адрес']);
        }]);
        $a=Product::factory()->create(['name'=>'Synthetic A','price'=>19890,'stock'=>10,'is_variable'=>false,'backorder'=>false]);
        $b=Product::factory()->create(['name'=>'Synthetic B','price'=>9000,'stock'=>10,'is_variable'=>false,'backorder'=>false]);
        $warehouse=Warehouse::create(['name'=>'Synthetic warehouse','is_active'=>true,'stock_mode'=>'quantity']);
        foreach([$a,$b] as $sku) $warehouse->productStocks()->create(['product_id'=>$sku->id,'quantity'=>10]);
        $warehouse->deliveryProfiles()->create(['name'=>'Synthetic delivery','coverage_type'=>'locations','directory_territories'=>[['region_id'=>'race48']],'base_price'=>3100,'service_tariffs'=>[]]);
        PaymentMethod::updateOrCreate(['code'=>'cash'],['name'=>'Synthetic cash','gateway'=>'manual','is_active'=>true,'is_enabled'=>true]);
        $offer=PrivatePriceLink::create(['name'=>'Synthetic prepared','product_id'=>$a->id,'price'=>16130,'is_prepared'=>true,'expires_at'=>now()->addDay()]);
        $service=app(PreparedOfferCheckout::class);
        $service->syncManagerRows($offer,$service->managerRows([['product_id'=>$a->id,'quantity'=>1,'price'=>16130],['product_id'=>$b->id,'quantity'=>1,'price'=>7500]]));
        $this->postJson('/api/v1/private-offers/activate',['token'=>$offer->rotateToken()])->assertOk();
        $prepared=$this->postJson('/api/v1/orders/one-click',['prepared_offer_id'=>$offer->id])->assertOk()->assertJsonPath('subtotal',23630)->json();
        config(['database.connections.prepared_race_writer'=>config('database.connections.mysql')]);
        $writer=DB::connection('prepared_race_writer');$this->assertNotSame($reader->getPdo(),$writer->getPdo());
        $hit=false;$lockedParent=false;$lockedRows=false;
        app('events')->listen(TransactionBeginning::class,function(TransactionBeginning $event)use(&$hit,$reader,$writer,$offer,$a,$b):void{
            if(!$hit&&$event->connection===$reader&&$reader->transactionLevel()===2){
                $hit=true;
                $writer->transaction(function()use($writer,$offer,$a,$b){
                    $writer->table('private_price_links')->where('id',$offer->id)->lockForUpdate()->first();
                    $this->assertSame(1,$writer->table('private_price_links')->where('id',$offer->id)->update(['price'=>16000]));
                    $this->assertSame(1,$writer->table('private_price_link_items')->where('private_price_link_id',$offer->id)->where('product_id',$a->id)->update(['price'=>16000]));
                    $this->assertSame(1,$writer->table('private_price_link_items')->where('private_price_link_id',$offer->id)->where('product_id',$b->id)->update(['price'=>7630]));
                });
                $this->assertSame(0,$writer->transactionLevel());
            }
        });
        DB::listen(static function(QueryExecuted $event)use(&$hit,&$lockedParent,&$lockedRows,$reader){
            if(!$hit||$event->connection!==$reader||!str_contains(strtolower($event->sql),'for update'))return;
            $lockedParent|=str_contains($event->sql,'private_price_links');
            $lockedRows|=str_contains($event->sql,'private_price_link_items');
        });
        try{
            $body=['prepared_offer_id'=>$offer->id,'directory_external_id'=>'race-house','delivery_type'=>'delivery','warehouse_id'=>$warehouse->id,
                'payment_method'=>'cash','contact_name'=>'Тест','contact_phone'=>'+79001234567','contact_email'=>'test@example.test','accept_offer'=>true,'accept_personal_data'=>true,
                'expected_subtotal'=>23630,'expected_pricing_signature'=>$prepared['pricing_signature'],'expected_fulfillment_cost'=>3100];
            $conflict=$this->withHeader('Idempotency-Key','prepared-mysql-race-00001')->postJson('/api/v1/orders',$body)->assertConflict()->assertJsonPath('code','price_changed')->assertJsonPath('subtotal',23630);
            $this->assertTrue($hit);$this->assertTrue((bool)$lockedParent);$this->assertTrue((bool)$lockedRows);
            $this->assertNotSame($prepared['pricing_signature'],$conflict->json('pricing_signature'));
            $this->assertDatabaseCount('orders',0);
            $this->assertEquals(0,$warehouse->productStocks()->sum('reserved_quantity'));
        } finally {DB::purge('prepared_race_writer');}
    }
}
