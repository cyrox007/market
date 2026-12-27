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
}
