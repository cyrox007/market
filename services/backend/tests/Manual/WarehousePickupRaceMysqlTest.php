<?php

namespace Tests\Manual;

use App\Filament\Resources\Shipping\Warehouses\ClosePickupPeriod;
use App\Models\Inventory\Warehouse;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

final class WarehousePickupRaceMysqlTest extends TestCase
{
    public function test_locked_range_reads_latest_committed_special_day(): void
    {
        $reader = DB::connection();
        if (getenv('CI') !== 'true' || ! app()->environment('testing') || $reader->getDriverName() !== 'mysql'
            || $reader->getDatabaseName() !== 'activity_audit_ci' || (string) $reader->getConfig('host') !== '127.0.0.1'
            || $reader->transactionLevel() !== 0 || ! empty($reader->getConfig('url'))) {
            throw new \RuntimeException('Expected freshly migrated isolated MySQL CI warehouse race profile.');
        }
        Http::preventStrayRequests();
        Role::findOrCreate('super_admin','web');
        $user=User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        $first=Warehouse::create(['name'=>'Synthetic bulk race first','source_type'=>'physical','stock_mode'=>'quantity','pickup_timezone'=>null]);
        $second=Warehouse::create(['name'=>'Synthetic bulk race second','source_type'=>'physical','stock_mode'=>'quantity','pickup_timezone'=>'Asia/Yekaterinburg']);
        // Another editor commits a special day after our outer snapshot is established.
        config(['database.connections.pickup_race_writer'=>config('database.connections.mysql')]);
        $writer=DB::connection('pickup_race_writer');
        $this->assertNotSame($reader->getPdo(),$writer->getPdo());
        $special=['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'13:00']]];
        $committed=false;
        $locked=false;
        app('events')->listen(TransactionBeginning::class,function (TransactionBeginning $event) use ($reader,$writer,$second,$special,&$committed): void {
            if ($event->connection !== $reader || $committed) return;
            $this->assertNull($reader->table('warehouses')->where('id',$second->id)->value('pickup_opening_exceptions'));
            $writer->transaction(function () use ($writer,$second,$special): void {
                $this->assertSame(1,$writer->table('warehouses')->where('id',$second->id)->update(['pickup_opening_exceptions'=>json_encode([$special],JSON_THROW_ON_ERROR)]));
            });
            $committed=true;
        });
        DB::listen(static function (QueryExecuted $event) use ($reader,&$locked): void {
            if ($event->connection === $reader && str_contains(strtolower($event->sql),'`warehouses`') && str_contains(strtolower($event->sql),'for update')) $locked=true;
        });
        try {
            $result=app(ClosePickupPeriod::class)->apply([$second->id,$first->id],'2027-01-01','2027-01-03');
            $this->assertTrue($committed);
            $this->assertTrue($locked);
            $this->assertSame(['updated'=>2,'unchanged'=>0,'added'=>5,'skipped'=>1,'defaulted_timezone'=>1],$result);
            $actual=collect($second->fresh()->pickup_opening_exceptions)->keyBy('date');
            $this->assertCount(3,$actual);
            $this->assertFalse($actual['2027-01-02']['is_closed']);
            $this->assertSame('10:00',$actual['2027-01-02']['intervals'][0]['opens']);
            $this->assertSame('13:00',$actual['2027-01-02']['intervals'][0]['closes']);
            $this->assertCount(3,$first->fresh()->pickup_opening_exceptions);
            $this->assertSame('Europe/Moscow',$first->fresh()->pickup_timezone);
            $this->assertSame('Asia/Yekaterinburg',$second->fresh()->pickup_timezone);
            $this->assertNull($first->fresh()->pickup_opening_hours);
        } finally {
            DB::purge('pickup_race_writer');
        }
    }
    public function test_stale_stock_payload_cannot_overwrite_committed_order_movement(): void
    {
        $reader = DB::connection();
        if (getenv('CI') !== 'true' || ! app()->environment('testing') || $reader->getDriverName() !== 'mysql'
            || $reader->getDatabaseName() !== 'activity_audit_ci' || (string) $reader->getConfig('host') !== '127.0.0.1'
            || $reader->transactionLevel() !== 0 || ! empty($reader->getConfig('url'))) {
            throw new \RuntimeException('Expected isolated MySQL CI warehouse race profile.');
        }
        Http::preventStrayRequests();
        $sku = \App\Models\Product\Product::factory()->create(['external_id'=>'SYNTH-FENCE-SKU','stock'=>1]);
        $source = Warehouse::create(['name'=>'Synthetic fence source','external_id'=>'SYNTH-FENCE-WH','source_type'=>'physical','stock_mode'=>'quantity']);
        $stock = $source->productStocks()->create(['product_id'=>$sku->id,'quantity'=>1]);
        $order = \App\Models\Order\Order::factory()->create();
        config(['database.connections.fence_race_writer'=>config('database.connections.mysql')]);
        $writer = DB::connection('fence_race_writer');
        $this->assertNotSame($reader->getPdo(),$writer->getPdo());
        try {
            $reader->transaction(function () use ($reader,$writer,$order,$stock,$source,$sku): void {
                // Initial consistent snapshot, as though API returned before the sale.
                $this->assertSame(1.0,(float)$reader->table('product_warehouse_stocks')->where('id',$stock->id)->value('quantity'));
                $this->assertFalse($reader->table('onec_order_stock_fences')->where('order_id',$order->id)->exists());
                $writer->transaction(function () use ($writer,$order,$stock,$source,$sku): void {
                    $writer->table('product_warehouse_stocks')->where('id',$stock->id)->lockForUpdate()->first();
                    $writer->table('product_warehouse_stocks')->where('id',$stock->id)->update(['quantity'=>0]);
                    $writer->table('onec_order_stock_fences')->insert(['order_id'=>$order->id,'warehouse_id'=>$source->id,
                        'product_id'=>$sku->id,'warehouse_external_id'=>'SYNTH-FENCE-WH','product_external_id'=>'SYNTH-FENCE-SKU',
                        'movement_state'=>'consumed','recorded_at'=>now()]);
                });
                $result=app(\App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction::class)
                    ->execute($sku,[['stockId'=>'SYNTH-FENCE-WH','count'=>1]],'SYNTH-FENCE-SKU');
                $this->assertSame(1,$result['blocked_stock_rows']);
            });
            $this->assertSame(0.0,(float)$stock->fresh()->quantity);
        } finally {
            DB::purge('fence_race_writer');
        }
    }

    public function test_cross_source_reserve_uses_current_mysql_stock_after_another_buyer_commits(): void
    {
        $reader = DB::connection();
        if (getenv('CI') !== 'true' || ! app()->environment('testing') || $reader->getDriverName() !== 'mysql'
            || $reader->getDatabaseName() !== 'activity_audit_ci' || (string) $reader->getConfig('host') !== '127.0.0.1'
            || $reader->transactionLevel() !== 0 || ! empty($reader->getConfig('url'))) {
            throw new \RuntimeException('Expected isolated MySQL CI warehouse race profile.');
        }
        Http::preventStrayRequests();
        $sku = \App\Models\Product\Product::factory()->create(['backorder'=>false]);
        $source = Warehouse::create(['name'=>'Synthetic pickup source','address'=>'Source','latitude'=>52.6,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>false]);
        $destination = Warehouse::create(['name'=>'Synthetic pickup destination','address'=>'Destination','latitude'=>54.9,'longitude'=>39.6,
            'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
        $stock = $source->productStocks()->create(['product_id'=>$sku->id,'quantity'=>5]);
        $quote = app(\App\Services\Shipping\WarehousePickup::class)->select($destination->id,null,
            [['product_id'=>$sku->id,'quantity'=>3]],['latitude'=>54.9,'longitude'=>39.6]);
        $this->assertSame($source->id,$quote['warehouse_id']);
        $this->assertSame($destination->id,$quote['pickup_destination']['warehouse_id']);
        config(['database.connections.cross_pickup_writer'=>config('database.connections.mysql')]);
        $writer=DB::connection('cross_pickup_writer');
        $this->assertNotSame($reader->getPdo(),$writer->getPdo());
        try {
            try {
                $reader->transaction(function () use ($reader,$writer,$stock,$quote): void {
                    $this->assertSame(0.0,(float) $reader->table('product_warehouse_stocks')->where('id',$stock->id)->value('reserved_quantity'));
                    // A second database session commits after the checkout snapshot.
                    $writer->transaction(fn () => $writer->table('product_warehouse_stocks')->where('id',$stock->id)->update(['reserved_quantity'=>3]));
                    $order=\App\Models\Order\Order::factory()->create(['status'=>'manager_processing','delivery_type'=>'pickup',
                        'address_snapshot'=>'Destination','payment_method'=>'cash','cooling_until'=>now()->addHour(),
                        'contact_email'=>'isolated-cross-pickup@example.test','fulfillment_snapshot'=>$quote]);
                    app(\App\Services\Shipping\WarehouseOrderStock::class)->reserve($order);
                });
                $this->fail('stale checkout must not reserve the same units');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('pickup_ready',$error->errors());
            }
            $this->assertSame(3.0,(float) $stock->fresh()->reserved_quantity);
            $this->assertSame(5.0,(float) $stock->fresh()->quantity);
            $this->assertSame(0,$destination->productStocks()->count());
            $this->assertFalse(\App\Models\Order\Order::where('contact_email','isolated-cross-pickup@example.test')->exists());
        } finally {
            DB::purge('cross_pickup_writer');
        }
    }
}
