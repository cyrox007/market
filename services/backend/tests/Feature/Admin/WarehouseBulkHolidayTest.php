<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse;
use App\Filament\Resources\Shipping\Warehouses\Pages\ListWarehouses;
use App\Models\Inventory\PhysicalSite;
use App\Models\Inventory\Warehouse;
use App\Models\Page\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class WarehouseBulkHolidayTest extends TestCase
{
    private function operator(string $role = 'super_admin'): void
    {
        \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::preventStrayRequests();
    }

    private function warehouse(array $attrs = []): Warehouse
    {
        return Warehouse::create($attrs + ['name'=>'Test warehouse','source_type'=>'physical','stock_mode'=>'quantity','pickup_timezone'=>'Europe/Moscow']);
    }

    // MySQL JSON normalizes object key order, not list order or value types.
    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        return array_map(fn ($item) => is_array($item) ? $this->canonical($item) : $item, $value);
    }

    private function apply(array $records, string $from = '2027-01-01', string $until = '2027-01-03')
    {
        return Livewire::test(ListWarehouses::class)->callTableBulkAction('closePickupPeriod', $records, ['from'=>$from,'until'=>$until]);
    }

    public function test_selected_warehouses_close_atomically_without_touching_store_or_other_schedules(): void
    {
        $this->operator();
        $special = ['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'13:00']]];
        $hours = [['day'=>1,'is_closed'=>true,'intervals'=>[]]];
        $first=$this->warehouse(['pickup_opening_exceptions'=>[$special],'pickup_opening_hours'=>$hours,'pickup_timezone'=>'Asia/Yekaterinburg']);
        $second=$this->warehouse(['pickup_timezone'=>null]);
        $other=$this->warehouse();
        $virtual=$this->warehouse(['source_type'=>'supplier','stock_mode'=>'availability']);
        $store=Store::create(['name'=>'Test store','slug'=>'bulk-store','phone'=>'+79000000000','warehouse_id'=>$first->id,'address'=>'Test address','city'=>'Test','timezone'=>'Europe/Moscow']);
        $this->apply([$first,$second])->assertHasNoTableBulkActionErrors();
        $this->assertSame($this->canonical([$special,['date'=>'2027-01-01','is_closed'=>true,'intervals'=>[]],['date'=>'2027-01-03','is_closed'=>true,'intervals'=>[]]]), $this->canonical($first->fresh()->pickup_opening_exceptions));
        $this->assertCount(3,$second->fresh()->pickup_opening_exceptions);
        $this->assertSame('Europe/Moscow',$second->fresh()->pickup_timezone);
        $this->assertSame('Asia/Yekaterinburg',$first->fresh()->pickup_timezone);
        $this->assertSame($this->canonical($hours),$this->canonical($first->fresh()->pickup_opening_hours));
        $this->assertNull($second->fresh()->pickup_opening_hours);
        $this->assertNull($other->fresh()->pickup_opening_exceptions);
        $this->assertNull($virtual->fresh()->pickup_opening_exceptions);
        $this->assertNull($store->fresh()->opening_exceptions);
        $before=$first->fresh()->pickup_opening_exceptions;
        $this->apply([$first,$second])->assertHasNoTableBulkActionErrors();
        $this->assertSame($before,$first->fresh()->pickup_opening_exceptions);
        $this->apply([$first,$second],'2027-01-03','2027-01-04')->assertHasNoTableBulkActionErrors();
        $this->assertCount(4,$first->fresh()->pickup_opening_exceptions);
        $this->assertSame($this->canonical($special),$this->canonical($first->fresh()->pickup_opening_exceptions[0]));
    }

    public function test_ineligible_warehouse_and_invalid_range_leave_all_unchanged(): void
    {
        $this->operator();
        $first=$this->warehouse(['pickup_timezone'=>null]);
        $virtual=$this->warehouse(['source_type'=>'manufacturer','stock_mode'=>'availability']);
        $missingTimezone=$this->warehouse();
        \Illuminate\Support\Facades\DB::table('warehouses')->where('id',$missingTimezone->id)->update(['pickup_timezone'=>'invalid-zone']);
        $orderOnly=$this->warehouse(['stock_mode'=>'availability']);
        foreach ([[$first,$virtual],[$first,$missingTimezone],[$first,$orderOnly]] as $records) {
            $this->apply($records)->assertNotified();
            $this->assertNull($first->fresh()->pickup_opening_exceptions);
            $this->assertNull($first->fresh()->pickup_timezone);
        }
        $this->apply([$first],'2027-02-01','2027-01-01')->assertNotified();
        $this->assertNull($first->fresh()->pickup_opening_exceptions);
        $this->apply([$first],'2027-01-01','2028-01-03')->assertNotified();
        $this->assertNull($first->fresh()->pickup_opening_exceptions);
        $this->apply([$first],'2027-01-01','2028-01-01')->assertHasNoTableBulkActionErrors();
        $this->assertCount(366,$first->fresh()->pickup_opening_exceptions);
        $second=$this->warehouse();
        $this->apply([$first,$second],'2028-01-02','2028-01-02')->assertNotified();
        $this->assertCount(366,$first->fresh()->pickup_opening_exceptions);
        $this->assertNull($second->fresh()->pickup_opening_exceptions);
    }

    public function test_manager_and_admin_can_use_existing_warehouse_edit_authority(): void
    {
        foreach (['manager','admin'] as $role) {
            $this->operator($role);
            $warehouse=$this->warehouse();
            $this->apply([$warehouse])->assertHasNoTableBulkActionErrors();
            $this->assertCount(3,$warehouse->fresh()->pickup_opening_exceptions);
        }
    }

    public function test_record_authorization_and_disappearing_selection_refuse_whole_operation(): void
    {
        $this->operator('manager');
        $first=$this->warehouse();
        $denied=$this->warehouse();
        \Illuminate\Support\Facades\Gate::before(function ($user, $ability, $arguments) use ($denied) {
            return $ability==='update' && ($arguments[0] ?? null) instanceof Warehouse && $arguments[0]->is($denied) ? false : null;
        });
        $this->apply([$first,$denied])->assertForbidden();
        $this->assertNull($first->fresh()->pickup_opening_exceptions);
        $this->assertNull($denied->fresh()->pickup_opening_exceptions);
        $absent=$this->warehouse();
        $absent->delete();
        $this->apply([$first,$absent])->assertNotified();
        $this->assertNull($first->fresh()->pickup_opening_exceptions);
    }

    public function test_selected_records_are_frozen_at_confirmation(): void
    {
        $this->operator();
        $first=$this->warehouse();
        $second=$this->warehouse();
        $page=Livewire::test(ListWarehouses::class)->mountTableBulkAction('closePickupPeriod',[$first]);
        $page->selectTableRecords([$first,$second])->setTableBulkActionData(['from'=>'2027-01-01','until'=>'2027-01-03'])
            ->callMountedTableBulkAction()->assertNotified();
        $this->assertNull($first->fresh()->pickup_opening_exceptions);
        $this->assertNull($second->fresh()->pickup_opening_exceptions);
    }

    public function test_viewer_cannot_use_bulk_operation(): void
    {
        $this->operator('viewer');
        $record=$this->warehouse();
        Livewire::test(ListWarehouses::class)->assertTableBulkActionHidden('closePickupPeriod');
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        try {
            app(\App\Filament\Resources\Shipping\Warehouses\ClosePickupPeriod::class)->apply([$record->id],'2027-01-01','2027-01-03');
        } finally {
            $this->assertNull($record->fresh()->pickup_opening_exceptions);
        }
        $this->assertNull($record->fresh()->pickup_opening_exceptions);
    }

    public function test_open_warehouse_editor_cannot_overwrite_new_bulk_exceptions(): void
    {
        $this->operator();
        $site=PhysicalSite::create(['name'=>'Site','address'=>'Test address','city'=>'Test','latitude'=>52.6,'longitude'=>39.6]);
        $record=$this->warehouse(['physical_site_id'=>$site->id]);
        $page=Livewire::test(EditWarehouse::class,['record'=>$record->getRouteKey()]);
        $this->apply([$record])->assertHasNoTableBulkActionErrors();
        $page->fillForm(['name'=>'Unsaved local edit'])->call('save')->assertHasFormErrors(['pickup_opening_exceptions'])->assertFormSet(['name'=>'Unsaved local edit']);
        $this->assertSame('Test warehouse',$record->fresh()->name);
        $this->assertCount(3,$record->fresh()->pickup_opening_exceptions);
    }
}
