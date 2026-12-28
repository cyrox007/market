<?php

namespace Tests\Feature\Actions\Inventory;

use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Product\Product;
use App\Services\Inventory\OneCOrderStockFence;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OneCOrderStockFenceTest extends TestCase
{
    public function test_confirmation_keeps_other_order_fences_and_refuses_inflight_refresh(): void
    {
        $product = Product::factory()->create(['external_id'=>'SKU']);
        $source = Warehouse::create(['name'=>'Source','external_id'=>'WH','source_type'=>'physical','stock_mode'=>'quantity']);
        $source->productStocks()->create(['product_id'=>$product->id,'quantity'=>2]);
        $terminal = Order::factory()->create(['status'=>'delivered']);
        $active = Order::factory()->create(['status'=>'manager_processing']);
        $quote = ['stock_mode'=>'quantity','warehouse_id'=>$source->id,'stock_state'=>'consumed','items'=>[['product_id'=>$product->id,'quantity'=>1]]];
        DB::transaction(function () use ($terminal,$active,$quote) {
            app(OneCOrderStockFence::class)->record($terminal->id,$quote);
            app(OneCOrderStockFence::class)->record($active->id,[...$quote,'stock_state'=>'reserved']);
        });
        $args = ['warehouse'=>$source->id,'product'=>$product->id,'--quantity'=>'2','--reference'=>'fixture'];
        $question = 'Confirm all local terminal movements for this exact source and SKU are included in the observed 1C stock, and all prior stock requests are drained?';
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        $this->artisan('inventory:confirm-1c-order-stock',$args)->assertFailed();
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>false,'catalog_import.config.svetofor_1c.legacy_catalog_sync_enabled'=>false]);
        $lock = \Illuminate\Support\Facades\Cache::lock('onec-stock-product:'.$product->id,900);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('inventory:confirm-1c-order-stock',$args)->expectsConfirmation($question,'yes')->assertFailed();
        } finally {
            $lock->release();
        }
        $this->artisan('inventory:confirm-1c-order-stock',$args)->expectsConfirmation($question,'yes')->assertSuccessful();
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$terminal->id,'confirmation_reference'=>'fixture']);
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$active->id,'confirmed_at'=>null]);
        $sync=app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $this->assertSame(1,$sync->execute($product,[['stockId'=>'WH','count'=>3]],'SKU')['blocked_stock_rows']);
        $this->assertEquals(2,$source->productStocks()->first()->quantity);
    }

    public function test_external_identity_reassignment_does_not_remove_fence(): void
    {
        $product = Product::factory()->create(['external_id'=>'SKU-ORIGINAL']);
        $source = Warehouse::create(['name'=>'Source','external_id'=>'WH-ORIGINAL','source_type'=>'physical','stock_mode'=>'quantity']);
        $source->productStocks()->create(['product_id'=>$product->id,'quantity'=>0]);
        $order = Order::factory()->create();
        $quote = ['stock_mode'=>'quantity','warehouse_id'=>$source->id,'stock_state'=>'consumed','items'=>[['product_id'=>$product->id,'quantity'=>1]]];
        DB::transaction(fn()=>app(OneCOrderStockFence::class)->record($order->id,$quote));
        $product->update(['external_id'=>'SKU-RENAMED']);
        $replacement = Product::factory()->create(['external_id'=>'SKU-ORIGINAL']);
        $source->productStocks()->create(['product_id'=>$replacement->id,'quantity'=>0]);
        $sync=app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class);
        $this->assertSame(1,$sync->execute($replacement,[['stockId'=>'WH-ORIGINAL','count'=>3]],'SKU-ORIGINAL')['blocked_stock_rows']);
        $this->assertSame(1,$sync->execute($product,[['stockId'=>'WH-ORIGINAL','count'=>3]],'SKU-RENAMED')['blocked_stock_rows']);
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,'warehouse_external_id'=>'WH-ORIGINAL','product_external_id'=>'SKU-ORIGINAL']);
    }

    public function test_backfill_counts_actual_sources_without_overwriting_confirmations_or_stock(): void
    {
        $product = Product::factory()->create();
        $source = Warehouse::create(['name'=>'Source']);
        $destination = Warehouse::create(['name'=>'Destination']);
        $source->productStocks()->create(['product_id'=>$product->id,'quantity'=>2]);
        DB::table('product_warehouse_stocks')->where('warehouse_id',$source->id)->where('product_id',$product->id)->update(['reserved_quantity'=>1]);
        $quote = ['stock_mode'=>'quantity','warehouse_id'=>$source->id,'pickup_destination'=>['warehouse_id'=>$destination->id],
            'stock_state'=>'reserved','reservation_version'=>2,'demand_reservation'=>true,'items'=>[['product_id'=>$product->id,'quantity'=>1]]];
        $order = Order::factory()->create(['fulfillment_snapshot'=>$quote]);
        $migration = require database_path('migrations/2026_12_28_230000_create_onec_order_stock_fences.php');
        $migration->up();
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,'warehouse_id'=>$source->id,'product_id'=>$product->id]);
        $this->assertDatabaseCount('onec_order_stock_fences',1);
        $this->assertDatabaseHas('product_warehouse_stocks',['warehouse_id'=>$source->id,'product_id'=>$product->id,'quantity'=>2,'reserved_quantity'=>1]);
        DB::table('onec_order_stock_fences')->where('order_id',$order->id)->update(['confirmed_at'=>now(),'confirmation_reference'=>'fixture']);
        $migration->up();
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,'confirmation_reference'=>'fixture']);
        DB::transaction(fn()=>app(OneCOrderStockFence::class)->record($order->id,[...$quote,'stock_state'=>'released']));
        $this->assertDatabaseHas('onec_order_stock_fences',['order_id'=>$order->id,'movement_state'=>'released','confirmed_at'=>null]);
    }
}
