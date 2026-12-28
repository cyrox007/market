<?php

namespace Tests\Feature\Actions\Inventory;

use App\Actions\Inventory\Sync\RunAutomaticOneCStockRefresh;
use App\Models\Inventory\Warehouse;
use App\Models\Product\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BulkOneCReconciliationTest extends TestCase
{
    private Warehouse $lp;
    private Warehouse $tu;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'catalog_import.config.svetofor_1c.base_url' => 'https://1c.test',
            'catalog_import.config.svetofor_1c.api_key' => 'synthetic-only',
            'catalog_import.config.svetofor_1c.stock_auto_enabled' => false,
            'catalog_import.config.svetofor_1c.stock_bulk_enabled' => true,
            'catalog_import.config.svetofor_1c.price_auto_enabled' => true,
            'catalog_import.config.svetofor_1c.stock_bulk_batch_size' => 2,
            'catalog_import.config.svetofor_1c.stock_bulk_batches_per_minute' => 2,
        ]);
        Http::preventStrayRequests();
        Queue::fake();
        $this->lp = Warehouse::create(['external_id'=>'LP00001','name'=>'Lipetsk']);
        $this->tu = Warehouse::create(['external_id'=>'Ту00001','name'=>'Tula','is_active'=>false]);
    }

    private function sku(string $external, array $fields = []): Product
    {
        $product = Product::factory()->create(['external_id'=>$external,'price'=>1200,'original_price'=>1500,'stock'=>9] + $fields);
        $product->warehouseStocks()->create(['warehouse_id'=>$this->lp->id,'quantity'=>9]);
        DB::table('product_warehouse_stocks')->where('product_id',$product->id)->update(['reserved_quantity'=>2]);
        return $product;
    }

    private function response(array $ids, ?callable $map = null): array
    {
        return ['version'=>1,'items'=>array_map(fn ($id) => $map ? $map($id) : $this->found($id),$ids)];
    }

    private function found(string $id, ?string $price = '1000.25', ?array $stocks = null): array
    {
        return ['externalId'=>$id,'status'=>'found','price'=>$price,
            'stocks'=>$stocks ?? [['stockId'=>'LP00001','count'=>'0.0000'],['stockId'=>'Ту00001','count'=>'5.0000']]];
    }

    public function test_bounded_batches_update_buyable_base_prices_and_explicit_stock_only(): void
    {
        $a=$this->sku('A'); $b=$this->sku('B'); $c=$this->sku('C'); $d=$this->sku('D'); $e=$this->sku('E');
        $b->update(['onec_price_locked'=>true]);
        $a->warehouseStocks()->create(['warehouse_id'=>$this->tu->id,'quantity'=>7]);
        Http::fake(function ($request) {
            $this->assertSame('POST',$request->method());
            $this->assertSame(['synthetic-only'],$request->header('X-API-TOKEN'));
            $this->assertLessThanOrEqual(2,count($request['externalIds']));
            return Http::response($this->response($request['externalIds'], fn ($id) => $id==='A'
                ? $this->found($id, '1000.25', [['stockId'=>'LP00001','count'=>'0.0000']])
                : $this->found($id)));
        });
        $this->artisan('inventory:refresh-1c-stocks-batch')->assertSuccessful();
        Http::assertNothingSent();
        Queue::fake(); // Exclude the fixture's stock-created events from this worker assertion.
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        $stats=app(RunAutomaticOneCStockRefresh::class)->execute();
        $this->assertSame(4,$stats['attempted']);
        $this->assertSame(2,$stats['requests']);
        $this->assertSame(3,$stats['price_changed']);
        $this->assertSame(1,$stats['price_locked']);
        $this->assertSame(1,$stats['missing_stock_rows']);
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$a->id,'last_result'=>'partial_snapshot','last_success_at'=>null]);
        $this->assertEquals(1000.25,$a->fresh()->price);
        $this->assertEquals(1500,$a->fresh()->original_price);
        $this->assertEquals(7,$a->fresh()->stock);
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$a->id,'warehouse_id'=>$this->lp->id,'quantity'=>0,'reserved_quantity'=>2]);
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$a->id,'warehouse_id'=>$this->tu->id,'quantity'=>7]);
        $this->assertEquals(1200,$b->fresh()->price);
        $this->assertEquals(5,$b->fresh()->stock);
        $this->assertFalse($this->tu->fresh()->is_active);
        $this->assertEquals(1200,$e->fresh()->price);
        app(RunAutomaticOneCStockRefresh::class)->execute();
        Http::assertSentCount(3);
        $this->assertEquals(1000.25,$e->fresh()->price);
        $this->assertDatabaseCount('products',5);
        Queue::assertNothingPushed();
    }

    public function test_partial_missing_unknown_and_bad_prices_preserve_existing_data(): void
    {
        $a=$this->sku('A'); $b=$this->sku('B'); $c=$this->sku('C'); $d=$this->sku('D');
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        Http::fake(fn ($request) => Http::response($this->response($request['externalIds'], fn ($id) => match($id) {
            'A' => ['externalId'=>'A','status'=>'missing','price'=>null,'stocks'=>null],
            'B' => $this->found('B','2000.00',[['stockId'=>'UNKNOWN','count'=>'2.0000']]),
            'C' => $this->found('C',null),
            default => $this->found('D','0.00'),
        })));
        $stats=app(RunAutomaticOneCStockRefresh::class)->execute();
        $this->assertSame(1,$stats['success']);
        $this->assertSame(3,$stats['failed']);
        $this->assertSame(1,$stats['price_unknown_price']);
        foreach ([$a,$b,$d] as $product) {
            $this->assertEquals(9,$product->fresh()->stock);
            $this->assertEquals(1200,$product->fresh()->price);
        }
        $this->assertEquals(5,$c->fresh()->stock);
        $this->assertEquals(1200,$c->fresh()->price);
        $this->assertDatabaseMissing('warehouses',['external_id'=>'UNKNOWN']);
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$a->id,'last_result'=>'missing']);
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$b->id,'last_result'=>'unknown_warehouse']);
    }

    public function test_explicit_onec_price_policy_supersedes_historical_table_price_without_mutating_dry_run(): void
    {
        $a=$this->sku('A'); $b=$this->sku('B');
        $run=DB::table('catalog_transfer_runs')->insertGetId(['status'=>'running','apply_enabled'=>true]);
        $file=DB::table('catalog_transfer_files')->insertGetId(['run_id'=>$run,'name'=>'synthetic','path'=>'synthetic','mapping'=>'{}','status'=>'done']);
        DB::table('catalog_transfer_rows')->insert(['run_id'=>$run,'file_id'=>$file,'row_number'=>1,'code'=>'B','status'=>'applied',
            'applied_product_id'=>$b->id,'source'=>json_encode(['product_data'=>['description'=>'historical table content']]),'price'=>1200,'table_applied_at'=>now()]);
        Http::fake(fn($request)=>Http::response($this->response($request['externalIds'])));
        $authority=app(\App\Services\Catalog\Transfer\TransferTableAuthority::class);
        $this->assertTrue($authority->owns($b,'price'));
        $this->assertTrue($authority->owns($b,'description'));
        config(['catalog_import.config.svetofor_1c.price_auto_enabled'=>false]);
        $disabled=app(RunAutomaticOneCStockRefresh::class)->preview();
        $this->assertSame(2,$disabled['price_disabled']);
        $this->assertFalse(RunAutomaticOneCStockRefresh::managesPrice($b));
        config(['catalog_import.config.svetofor_1c.price_auto_enabled'=>true]);
        $this->assertTrue(RunAutomaticOneCStockRefresh::managesPrice($b)); // scheduler is deliberately OFF
        $stats=app(RunAutomaticOneCStockRefresh::class)->preview();
        $this->assertTrue($stats['complete']);
        $this->assertSame(0,$stats['price_authority_conflict']);
        $this->assertSame(2,$stats['price_changed']);
        $this->assertSame(4,$stats['stock_rows_changed']);
        foreach ([$a,$b] as $product) {
            $this->assertEquals(1200,$product->fresh()->price);
            $this->assertEquals(9,$product->fresh()->stock);
            $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$product->id,'warehouse_id'=>$this->lp->id,'quantity'=>9,'reserved_quantity'=>2]);
        }
        $this->assertDatabaseCount('onec_stock_refresh_states',0);
        $stats=app(RunAutomaticOneCStockRefresh::class)->initialPass();
        $this->assertSame(2,$stats['price_changed']);
        $this->assertEquals(1000.25,$b->fresh()->price);
        $this->assertEquals(1500,$b->fresh()->original_price);
        $this->assertEquals(5,$b->fresh()->stock);
        $this->assertTrue($authority->owns($b,'price'));
        $this->assertTrue($authority->owns($b,'description'));
        $this->assertDatabaseHas('catalog_transfer_rows',['applied_product_id'=>$b->id,'price'=>1200]);
    }

    public function test_derived_price_failure_retries_after_physical_commit_without_rewriting_stock(): void
    {
        $product = $this->sku('DERIVED-RETRY');
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        Http::fake(fn($request)=>Http::response($this->response($request['externalIds'])));
        $this->mock(\App\Services\Product\SellableBundle::class, function ($mock) use ($product): void {
            $mock->shouldReceive('syncOffersUsingComponent')->once()->with((int)$product->id)->andThrow(new \RuntimeException('synthetic derived failure'));
        });
        $stats = app(RunAutomaticOneCStockRefresh::class)->execute();
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(1, $stats['failures']['derived_pending']);
        $this->assertEquals(1000.25, $product->fresh()->price);
        $this->assertEquals(5, $product->fresh()->stock);
        $this->assertDatabaseHas('onec_stock_refresh_states', ['product_id'=>$product->id,'last_price_result'=>'derived_pending','last_result'=>'derived_pending']);
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$product->id,'warehouse_id'=>$this->lp->id,'quantity'=>0,'reserved_quantity'=>2]);
        DB::table('onec_stock_refresh_states')->where('product_id',$product->id)->update(['next_attempt_at'=>now()->subMinute()]);
        $this->mock(\App\Services\Product\SellableBundle::class, function ($mock) use ($product): void {
            $mock->shouldReceive('syncOffersUsingComponent')->once()->with((int)$product->id);
        });
        $stats = app(RunAutomaticOneCStockRefresh::class)->execute();
        $this->assertSame(1, $stats['success']);
        $this->assertSame(0, $stats['stock_rows_changed']);
        $this->assertSame(1, $stats['price_unchanged']);
        $this->assertDatabaseHas('onec_stock_refresh_states', ['product_id'=>$product->id,'last_price_result'=>'unchanged','last_result'=>'success']);
    }

    public function test_failed_batch_never_advances_dry_run_cursor_and_does_not_send_followup_requests(): void
    {
        $a=$this->sku('A'); $b=$this->sku('B'); $c=$this->sku('C');
        Http::fake(['*'=>Http::response(['message'=>'synthetic upstream unavailable'],503)]);
        $stats=app(RunAutomaticOneCStockRefresh::class)->preview();
        $this->assertSame(0,$stats['last_product_id']);
        $this->assertFalse($stats['complete']);
        $this->assertSame(1,$stats['requests']);
        $this->assertDatabaseCount('onec_stock_refresh_states',0);
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true]);
        app(RunAutomaticOneCStockRefresh::class)->execute();
        Http::assertSentCount(2);
        $this->assertDatabaseCount('onec_stock_refresh_states',2);
        $this->assertEquals(9,$a->fresh()->stock);
    }

    public function test_single_legacy_automatic_snapshot_never_zeroes_an_omitted_warehouse(): void
    {
        $a=$this->sku('A');
        $a->warehouseStocks()->create(['warehouse_id'=>$this->tu->id,'quantity'=>7]);
        Http::fake(['*'=>Http::response([['stockId'=>'LP00001','count'=>0]])]);
        $this->assertSame('partial_snapshot',app(\App\Actions\Inventory\Sync\RefreshProductStocksFrom1CAction::class)->executeAutomatic($a->id,'A'));
        $this->assertDatabaseHas('product_warehouse_stocks',['product_id'=>$a->id,'warehouse_id'=>$this->tu->id,'quantity'=>7]);
        $this->assertEquals(7,$a->fresh()->stock);
    }
    public function test_bounded_300_synthetic_positions_use_two_bulk_http_calls(): void
    {
        config(['catalog_import.config.svetofor_1c.stock_auto_enabled'=>true,
            'catalog_import.config.svetofor_1c.stock_bulk_batch_size'=>200,
            'catalog_import.config.svetofor_1c.stock_bulk_batches_per_minute'=>2]);
        Product::withoutEvents(function (): void {
            foreach (range(1,300) as $i) {
                Product::factory()->create(['external_id'=>"P-$i",'price'=>1200,'stock'=>9]);
            }
        });
        Http::fake(fn($request)=>Http::response($this->response($request['externalIds'])));
        $start=hrtime(true);
        $stats=app(RunAutomaticOneCStockRefresh::class)->execute();
        $elapsed=(hrtime(true)-$start)/1e9;
        $this->assertSame(300,$stats['success']);
        $this->assertSame(2,$stats['requests']);
        $this->assertSame(300,$stats['price_changed']);
        $this->assertSame(600,$stats['stock_rows_changed']);
        $this->assertDatabaseCount('products',300);
        Http::assertSentCount(2);
        fwrite(STDOUT,sprintf("BULK_SYNTHETIC_300 two_http_requests elapsed=%.3fs\n",$elapsed));
    }
    public function test_one_time_initial_pass_with_legacy_api_prioritizes_only_existing_changed_ids(): void
    {
        $this->freezeTime();
        config(['catalog_import.config.svetofor_1c.stock_bulk_enabled'=>false,
            'catalog_import.config.svetofor_1c.stock_auto_batch_size'=>2]);
        $a=$this->sku('A'); $b=$this->sku('B'); $c=$this->sku('C');
        Http::fake(function ($request) {
            $this->assertSame('GET',$request->method());
            $url=$request->url();
            if (str_contains($url,'stock-changed')) {
                return Http::response([['id'=>1,'externalId'=>'B'],['id'=>2,'externalId'=>'C'],['id'=>3,'externalId'=>'NOT-LOCAL']]);
            }
            if (str_ends_with($url,'/stocks')) {
                return Http::response([['stockId'=>'LP00001','count'=>3]]);
            }
            $id=basename(dirname(parse_url($url,PHP_URL_PATH)));
            return Http::response(['externalId'=>$id,'price'=>1450.25]);
        });
        $changedAfter=now()->subHour()->utc()->format('Y-m-d\TH:i:s\Z');
        $worker=app(RunAutomaticOneCStockRefresh::class);
        $preview=$worker->prioritizeChanged($changedAfter,true);
        $this->assertSame(2,$preview['existing_positions']);
        $this->assertDatabaseCount('onec_stock_refresh_states',0);
        $priority=$worker->prioritizeChanged($changedAfter,false);
        $this->assertSame(3,$priority['upstream_ids']);
        $this->assertDatabaseCount('onec_stock_refresh_states',2);
        $dryRun=$worker->preview(0,1,true);
        $this->assertSame($b->id,$dryRun['last_product_id']);
        $this->assertSame(2,$dryRun['requests']);
        $this->assertEquals(1200,$b->fresh()->price);
        $first=$worker->initialPass(0,1,true);
        $this->assertSame($b->id,$first['last_product_id']);
        $this->assertFalse($first['complete']);
        $this->assertEquals(1450.25,$b->fresh()->price);
        $this->assertEquals(3,$b->fresh()->stock);
        $next=$worker->initialPass($first['last_product_id'],1,true);
        $this->assertTrue($next['complete']);
        $this->assertEquals(1450.25,$c->fresh()->price);
        $this->assertEquals(1200,$a->fresh()->price);
        $this->assertFalse(RunAutomaticOneCStockRefresh::enabled());
        $this->assertDatabaseCount('products',3);
        // Two independent list reads (dry and mark) and one pair per single SKU pass.
        Http::assertSentCount(8);
    }

    public function test_legacy_price_error_does_not_apply_stock_and_initial_cursor_does_not_advance(): void
    {
        config(['catalog_import.config.svetofor_1c.stock_bulk_enabled'=>false]);
        $a=$this->sku('A');
        Http::fake(fn($request)=>str_ends_with($request->url(),'/stocks')
            ? Http::response([['stockId'=>'LP00001','count'=>0]])
            : Http::response(['externalId'=>'WRONG','price'=>120]));
        $stats=app(RunAutomaticOneCStockRefresh::class)->initialPass(0,1);
        $this->assertFalse($stats['complete']);
        $this->assertSame(0,$stats['last_product_id']);
        $this->assertEquals(9,$a->fresh()->stock);
        $this->assertEquals(1200,$a->fresh()->price);
        $this->assertDatabaseHas('onec_stock_refresh_states',['product_id'=>$a->id,'last_result'=>'invalid_snapshot']);
        Http::assertSentCount(2);
    }
}
