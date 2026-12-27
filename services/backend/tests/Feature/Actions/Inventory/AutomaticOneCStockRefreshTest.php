<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Inventory;

use App\Models\Inventory\Warehouse;
use App\Models\Product\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutomaticOneCStockRefreshTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'catalog_import.config.svetofor_1c.base_url' => 'https://1c.test',
            'catalog_import.config.svetofor_1c.api_key' => 'synthetic-only',
            'catalog_import.config.svetofor_1c.stock_auto_enabled' => false,
            'catalog_import.config.svetofor_1c.stock_auto_batch_size' => 2,
            'catalog_import.config.svetofor_1c.stock_auto_interval_minutes' => 720,
        ]);
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function product(?string $external): Product
    {
        return Product::factory()->create(['external_id'=>$external,'name'=>'Synthetic card','price'=>1200,'stock'=>9]);
    }

    public function test_default_off_and_nonoverlapping_independent_worker_is_bounded(): void
    {
        $a=$this->product('A'); $b=$this->product('B'); $c=$this->product('C'); $this->product(null);
        Warehouse::create(['external_id'=>'LP00001','name'=>'Lipetsk']);
        Http::fake(['https://1c.test/*'=>Http::response([['stockId'=>'LP00001','count'=>3]])]);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        Http::assertNothingSent();
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        $lock=Cache::lock('onec-stock-auto-batch',900);
        $this->assertTrue($lock->get());
        try { $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful(); } finally { $lock->release(); }
        Http::assertNothingSent();
        DB::table('jobs')->insert(['queue'=>'integration-1c','payload'=>'synthetic-old-job','attempts'=>0,'available_at'=>1,'created_at'=>1]);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertEquals(3,$a->fresh()->stock);
        $this->assertEquals(3,$b->fresh()->stock);
        $this->assertEquals(9,$c->fresh()->stock);
        $this->assertDatabaseCount('onec_stock_refresh_states',2);
        $this->assertDatabaseHas('jobs',['queue'=>'integration-1c','attempts'=>0]);
        Queue::assertNothingPushed();
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertEquals(3,$c->fresh()->stock);
        $this->assertDatabaseCount('products',4);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        Http::assertSentCount(3);
    }

    public function test_failure_does_not_zero_stocks_and_other_products_progress_then_retry(): void
    {
        $a=$this->product('A'); $b=$this->product('B'); $c=$this->product('C');
        $lp=Warehouse::create(['external_id'=>'LP00001','name'=>'Lipetsk','is_active'=>true,'pickup_enabled'=>true]);
        $tu=Warehouse::create(['external_id'=>'Tu000002567','name'=>'Tula','is_active'=>false,'pickup_enabled'=>false]);
        $a->warehouseStocks()->create(['warehouse_id'=>$lp->id,'quantity'=>9]);
        DB::table('product_warehouse_stocks')->where('product_id',$a->id)->update(['reserved_quantity'=>2]);
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        $this->freezeTime();
        $attempt=0;
        Http::fake(function ($request) use (&$attempt) {
            if (str_contains($request->url(),'/A/stocks') && ++$attempt === 1) return Http::response([],200);
            return Http::response([['stockId'=>'LP00001','count'=>5],['stockId'=>'Tu000002567','count'=>4]]);
        });
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $this->assertEquals(9,$a->fresh()->stock);
        $this->assertEquals(9,$b->fresh()->stock); // valid snapshot totals 5+4
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$a->id,'last_result'=>'invalid_snapshot','failure_count'=>1]);
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$b->id,'last_result'=>'success','failure_count'=>0]);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$c->id,'last_result'=>'success']);
        $this->travel(6)->minutes();
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$a->id,'last_result'=>'success','failure_count'=>0]);
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$a->id,'warehouse_id'=>$lp->id,'quantity'=>5,'reserved_quantity'=>2]);
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$a->id,'warehouse_id'=>$tu->id,'quantity'=>4]);
        $this->assertFalse($tu->fresh()->is_active);
        $this->assertTrue($lp->fresh()->pickup_enabled);
        $this->assertEquals(1200,$a->fresh()->price);
        $this->assertSame('Synthetic card',$a->fresh()->name);
    }
    public function test_invalid_or_partial_payload_never_erases_reservations_or_existing_stock(): void
    {
        $product=$this->product('P');
        $warehouse=Warehouse::create(['external_id'=>'LP00001','name'=>'Original','is_active'=>true]);
        $product->warehouseStocks()->create(['warehouse_id'=>$warehouse->id,'quantity'=>9]);
        DB::table('product_warehouse_stocks')->where('product_id',$product->id)->update(['reserved_quantity'=>2]);
        $action=app(\App\Actions\Inventory\Sync\RefreshProductStocksFrom1CAction::class);
        $responses=[
            [[],200], [[['stockId'=>'LP00001','count'=>'invalid']],200],
            [[['stockId'=>'LP00001','count'=>3],['stockId'=>'lp00001','count'=>1]],200],
            [['data'=>[['stockId'=>'LP00001','count'=>0]],'next'=>'page2'],200],
            [[['stockId'=>'LP00001','count'=>-1]],200], [['message'=>'synthetic'],503],
        ];
        $sequence=Http::sequence();
        foreach ($responses as [$payload,$status]) {
            $sequence->push($payload,$status);
        }
        $sequence->push([['stockId'=>'LP00001','count'=>0],['stockId'=>'UNKNOWN-WH','count'=>5]]);
        $sequence->push([['stockId'=>'LP00001','count'=>0]]);
        Http::fake(['https://1c.test/*'=>$sequence]);
        foreach ($responses as [$payload,$status]) {
            $this->assertSame($status === 503 ? 'failed' : 'invalid_snapshot',$action->executeAutomatic($product->id,'P'));
            $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$product->id,'warehouse_id'=>$warehouse->id,'quantity'=>9,'reserved_quantity'=>2]);
        }
        $this->assertSame('unknown_warehouse',$action->executeAutomatic($product->id,'P'));
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$product->id,'warehouse_id'=>$warehouse->id,'quantity'=>9,'reserved_quantity'=>2]);
        $this->assertDatabaseMissing('warehouses',['external_id'=>'UNKNOWN-WH']);
        $this->assertEquals(9,$product->fresh()->stock);
        $this->assertSame('success',$action->executeAutomatic($product->id,'P'));
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$product->id,'warehouse_id'=>$warehouse->id,'quantity'=>0,'reserved_quantity'=>2]);
        $this->assertSame('Original',$warehouse->fresh()->name);
        $this->assertDatabaseCount('products',1);
    }

    public function test_identity_changes_and_duplicate_codes_are_not_applied(): void
    {
        $product=$this->product('ORIGINAL');
        $action=app(\App\Actions\Inventory\Sync\RefreshProductStocksFrom1CAction::class);
        Http::fake(function () use ($product) {
            $product->update(['external_id'=>'NEW']);
            return Http::response([['stockId'=>'LP00001','count'=>5]]);
        });
        $this->assertSame('identity_changed',$action->executeAutomatic($product->id,'ORIGINAL'));
        $this->assertDatabaseCount('product_warehouse_stocks',0);
        $this->assertEquals(9,$product->fresh()->stock);
        Http::assertSentCount(1);
        $this->assertSame('identity_changed',$action->executeAutomatic(999999,'NO-SUCH-PRODUCT'));
        Http::assertSentCount(1);
    }

    public function test_status_reports_one_success_not_whole_catalog_and_new_due_after_interval(): void
    {
        $a=$this->product('A'); $b=$this->product('B'); $c=$this->product('C');
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        $this->freezeTime();
        Warehouse::create(['external_id'=>'LP00001','name'=>'Lipetsk']);
        Http::fake(['https://1c.test/*'=>Http::response([['stockId'=>'LP00001','count'=>2]])]);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $refresh=app(\App\Actions\Inventory\Sync\RunAutomaticOneCStockRefresh::class);
        $status=$refresh->status();
        $this->assertSame(2,$status['successful_positions']);
        $this->assertSame(1,$status['due']);
        $this->assertNotNull($status['last_success']);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $this->assertSame(0,$refresh->status()['due']);
        $this->travel(721)->minutes();
        $this->assertSame(3,$refresh->status()['due']);
        $a->delete();
        $this->assertDatabaseMissing('onec_stock_refresh_states',['product_id'=>$a->id]);
    }
    public function test_worker_refuses_insecure_configuration_without_attempting_any_position(): void
    {
        $this->product('A');
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true,
            'catalog_import.config.svetofor_1c.base_url'=>'http://1c.test']);
        Http::fake();
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseCount('onec_stock_refresh_states',0);
    }

    public function test_existing_filament_widget_displays_aggregate_progress_without_payload(): void
    {
        $this->product('A');
        \Spatie\Permission\Models\Role::findOrCreate('super_admin','web');
        $manager=\App\Models\User::factory()->create();
        $manager->assignRole('super_admin');
        $this->actingAs($manager);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin_sv'));
        \Livewire\Livewire::test(\App\Filament\Widgets\OneCStockRefreshWidget::class)
            ->assertSee('Автоматическое обновление')->assertSee('Выключено')
            ->assertSee('Ожидают обновления: 1')->assertSee('Успешно проверены хотя бы раз: 0');
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        Warehouse::create(['external_id'=>'LP00001','name'=>'Lipetsk']);
        Http::fake(['https://1c.test/*'=>Http::response([['stockId'=>'LP00001','count'=>3]])]);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        \Livewire\Livewire::test(\App\Filament\Widgets\OneCStockRefreshWidget::class)
            ->assertSee('Включено')->assertSee('Ожидают обновления: 0')
            ->assertSee('Успешно проверены хотя бы раз: 1')->assertDontSee('synthetic-only');
    }
    public function test_unknown_mapping_is_counted_for_operator_and_retried_after_mapping(): void
    {
        $product=$this->product('A');
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        $this->freezeTime();
        Http::fake(['https://1c.test/*'=>Http::response([['stockId'=>'Tu000002567','count'=>4]])]);
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $refresh=app(\App\Actions\Inventory\Sync\RunAutomaticOneCStockRefresh::class);
        $this->assertSame(1,$refresh->status()['unknown_warehouse']);
        $this->assertSame(0,$refresh->status()['successful_positions']);
        $this->assertDatabaseCount('product_warehouse_stocks',0);
        $this->assertDatabaseMissing('warehouses',['external_id'=>'Tu000002567']);
        Warehouse::create(['external_id'=>'Tu000002567','name'=>'Tula']);
        $this->travel(6)->minutes();
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        $this->assertSame(0,$refresh->status()['unknown_warehouse']);
        $this->assertSame(1,$refresh->status()['successful_positions']);
        $this->assertEquals(4,$product->fresh()->stock);
    }
}
