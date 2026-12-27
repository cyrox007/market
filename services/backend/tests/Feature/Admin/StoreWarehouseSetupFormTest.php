<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Shipping\Warehouses\Pages\CreateWarehouse;
use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Models\Inventory\PhysicalSite;
use App\Models\Inventory\Warehouse;
use App\Models\Page\Store;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StoreWarehouseSetupFormTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('super_admin', 'web');
        $user = User::factory()->create();
        $user->assignRole('super_admin');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Http::preventStrayRequests();
    }

    private function site(): PhysicalSite
    {
        return PhysicalSite::create(['name' => 'Головной офис', 'address' => 'Липецк, д. 10', 'city' => 'Липецк',
            'address_external_id' => '123', 'address_snapshot' => ['selectionId' => '123::10', 'path' => [['kind' => 'locality', 'name' => 'Липецк']]],
            'latitude' => 52.6, 'longitude' => 39.6]);
    }

    public function test_operator_can_create_shop_using_existing_warehouse_and_shared_site(): void
    {
        $site = $this->site();
        $warehouse = Warehouse::create(['name' => 'Склад при магазине', 'physical_site_id' => $site->id]);
        Livewire::test(CreateStore::class)->fillForm([
            'name' => 'Магазин', 'slug' => 'shop', 'phone' => '+79000000000', 'store_stock_mode' => 'warehouse',
            'warehouse_id' => $warehouse->id, 'physical_site_id' => $site->id,
        ])->call('create')->assertHasNoFormErrors();
        $store = Store::where('slug', 'shop')->firstOrFail();
        $this->assertSame($warehouse->id, $store->warehouse_id);
        $this->assertSame('Europe/Moscow',$store->timezone);
        $this->assertSame($site->address, $store->address);
        $this->assertSame(1, Warehouse::count());
        Http::assertNothingSent();
    }

    public function test_operator_can_create_warehouse_at_existing_site_without_duplicate_address(): void
    {
        $site = $this->site();
        Livewire::test(CreateWarehouse::class)->fillForm([
            'name' => 'Склад', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'physical_site_id' => $site->id,
        ])->call('create')->assertHasNoFormErrors();
        $warehouse = Warehouse::firstOrFail();
        $this->assertSame($site->id, $warehouse->physical_site_id);
        $this->assertSame($site->address, $warehouse->address);
        $this->assertSame('Europe/Moscow',$warehouse->pickup_timezone);
        Http::assertNothingSent();
    }

    public function test_shared_weekly_editor_preserves_unconfigured_and_complex_schedule_on_unrelated_save(): void
    {
        $site = $this->site();
        $hours = [['day'=>5,'is_closed'=>false,'intervals'=>[['opens'=>'09:00','closes'=>'12:00'],['opens'=>'13:00','closes'=>'17:30']]],
            ['day'=>7,'is_closed'=>true,'intervals'=>[]]];
        $warehouse = Warehouse::create(['name'=>'Partial warehouse','physical_site_id'=>$site->id,'pickup_timezone'=>'Europe/Moscow',
            'pickup_opening_hours'=>$hours,'pickup_enabled'=>true]);
        $store = Store::create(['name'=>'Unconfigured store','slug'=>'unconfigured-store','phone'=>'+79000000000',
            'physical_site_id'=>$site->id,'warehouse_id'=>$warehouse->id,'address'=>$site->address,'city'=>$site->city,'timezone'=>'Europe/Moscow']);
        Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->assertSee('Пн–Пт рабочие, Сб–Вс выходные')->assertFormSet(['pickup_opening_hours'=>$hours])
            ->fillForm(['name'=>'Partial warehouse edited'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($hours,$warehouse->fresh()->pickup_opening_hours);
        Livewire::test(\App\Filament\Resources\Stores\Pages\EditStore::class,['record'=>$store->getRouteKey()])
            ->assertSee('Пн–Пт рабочие, Сб–Вс выходные')->assertFormSet(['opening_hours'=>null])
            ->fillForm(['name'=>'Unconfigured store edited'])->call('save')->assertHasNoFormErrors();
        // Weekly unknown is preserved literally. The pre-existing native
        // exception repeater represents an empty list as [] after save.
        $this->assertNull($store->fresh()->opening_hours);
        $this->assertSame([], $store->fresh()->opening_exceptions);
        Http::assertNothingSent();
    }

    public function test_existing_blank_warehouse_defaults_to_moscow_only_when_configuring_schedule(): void
    {
        $site = $this->site();
        $warehouse = Warehouse::create(['name'=>'Legacy warehouse','physical_site_id'=>$site->id,'pickup_timezone'=>null]);
        $page=Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->assertFormSet(['pickup_timezone'=>'Europe/Moscow']);
        $page->fillForm(['name'=>'Legacy renamed'])->call('save')->assertHasNoFormErrors();
        $this->assertNull($warehouse->fresh()->pickup_timezone);
        $this->assertNull($warehouse->fresh()->pickup_opening_hours);
        $hours=[['day'=>1,'is_closed'=>false,'intervals'=>[['opens'=>'09:00','closes'=>'18:00']]]];
        Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->assertFormSet(['pickup_timezone'=>'Europe/Moscow'])->fillForm(['pickup_opening_hours'=>$hours])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Europe/Moscow',$warehouse->fresh()->pickup_timezone);
        $this->assertSame($hours,$warehouse->fresh()->pickup_opening_hours);
    }

    public function test_existing_blank_warehouse_holiday_only_uses_moscow_without_inventing_weekly_hours(): void
    {
        $site=$this->site();
        $warehouse=Warehouse::create(['name'=>'Legacy holiday warehouse','physical_site_id'=>$site->id]);
        $action=\Filament\Actions\Testing\TestAction::make('closePeriod')->schemaComponent('pickup_opening_exceptions','form');
        $page=Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->assertFormSet(['pickup_timezone'=>'Europe/Moscow'])->callAction($action,['from'=>'2027-01-01','until'=>'2027-01-02'])->assertHasNoActionErrors();
        $this->assertNull($warehouse->fresh()->pickup_timezone);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame('Europe/Moscow',$warehouse->fresh()->pickup_timezone);
        $this->assertNull($warehouse->fresh()->pickup_opening_hours);
        $this->assertCount(2,$warehouse->fresh()->pickup_opening_exceptions);
    }

    public function test_existing_non_moscow_timezone_is_preserved_in_both_editors(): void
    {
        $site=$this->site();
        $warehouse=Warehouse::create(['name'=>'East warehouse','physical_site_id'=>$site->id,'pickup_timezone'=>'Asia/Yekaterinburg']);
        $store=Store::create(['name'=>'East store','slug'=>'east-store','phone'=>'+79000000000','physical_site_id'=>$site->id,
            'address'=>$site->address,'city'=>$site->city,'timezone'=>'Asia/Yekaterinburg']);
        Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->assertFormSet(['pickup_timezone'=>'Asia/Yekaterinburg'])->fillForm(['name'=>'East warehouse updated'])->call('save')->assertHasNoFormErrors();
        Livewire::test(\App\Filament\Resources\Stores\Pages\EditStore::class,['record'=>$store->getRouteKey()])
            ->assertFormSet(['timezone'=>'Asia/Yekaterinburg'])->fillForm(['name'=>'East store updated'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Asia/Yekaterinburg',$warehouse->fresh()->pickup_timezone);
        $this->assertSame('Asia/Yekaterinburg',$store->fresh()->timezone);
    }

    public function test_shared_weekly_editor_validates_invalid_intervals_before_persisting(): void
    {
        $site = $this->site();
        $warehouse = Warehouse::create(['name'=>'Empty schedule','physical_site_id'=>$site->id,'pickup_timezone'=>'Europe/Moscow']);
        $invalid = [['day'=>1,'is_closed'=>false,'intervals'=>[['opens'=>'09:00','closes'=>'12:00'],['opens'=>'11:00','closes'=>'15:00']]]];
        Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->fillForm(['pickup_opening_hours'=>$invalid])->call('save')->assertHasFormErrors(['pickup_opening_hours']);
        $this->assertNull($warehouse->fresh()->pickup_opening_hours);
        Http::assertNothingSent();
    }

    public function test_close_holiday_period_preserves_existing_special_date_until_explicit_save(): void
    {
        $site = $this->site();
        $special = ['date'=>'2027-01-02','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'14:00']]];
        $warehouse = Warehouse::create(['name'=>'Holiday warehouse','physical_site_id'=>$site->id,'pickup_timezone'=>'Europe/Moscow',
            'pickup_opening_exceptions'=>[$special]]);
        $action = \Filament\Actions\Testing\TestAction::make('closePeriod')->schemaComponent('pickup_opening_exceptions','form');
        $page=Livewire::test(\App\Filament\Resources\Shipping\Warehouses\Pages\EditWarehouse::class,['record'=>$warehouse->getRouteKey()])
            ->assertActionExists($action)->callAction($action,['from'=>'2027-01-01','until'=>'2027-01-03'])->assertHasNoActionErrors();
        $this->assertSame([$special],$warehouse->fresh()->pickup_opening_exceptions);
        $page->call('save')->assertHasNoFormErrors();
        $actual=collect($warehouse->fresh()->pickup_opening_exceptions)->keyBy('date');
        $this->assertCount(3,$actual);
        $this->assertSame($special,$actual['2027-01-02']);
        $this->assertEquals(['date'=>'2027-01-01','is_closed'=>true,'intervals'=>[]],$actual['2027-01-01']);
        $this->assertEquals(['date'=>'2027-01-03','is_closed'=>true,'intervals'=>[]],$actual['2027-01-03']);
    }

    public function test_store_holiday_period_validation_and_individual_change(): void
    {
        $site = $this->site();
        $store = Store::create(['name'=>'Holiday store','slug'=>'holiday-store','phone'=>'+79000000000','physical_site_id'=>$site->id,
            'address'=>$site->address,'city'=>$site->city,'timezone'=>'Europe/Moscow']);
        $action = \Filament\Actions\Testing\TestAction::make('closePeriod')->schemaComponent('opening_exceptions','form');
        $component = Livewire::test(\App\Filament\Resources\Stores\Pages\EditStore::class,['record'=>$store->getRouteKey()]);
        $component->callAction($action,['from'=>'2027-01-03','until'=>'2027-01-01'])->assertNotified('Период не добавлен');
        $this->assertEmpty($component->get('data.opening_exceptions'));
        $component->call('unmountAction')->callAction($action,['from'=>'2026-12-31','until'=>'2027-01-02'])->assertHasNoActionErrors();
        $this->assertNull($store->fresh()->opening_exceptions);
        $component->call('save')->assertHasNoFormErrors();
        $actual=$store->fresh()->opening_exceptions;
        $this->assertSame(['2026-12-31','2027-01-01','2027-01-02'],array_column($actual,'date'));
        $actual[1]['is_closed'] = false;
        $actual[1]['intervals'] = [['opens'=>'11:00','closes'=>'15:00']];
        $reopened=Livewire::test(\App\Filament\Resources\Stores\Pages\EditStore::class,['record'=>$store->getRouteKey()]);
        $raw=$reopened->get('data.opening_exceptions');
        $this->assertSame($store->fresh()->opening_exceptions,array_values($raw));
        $key=array_keys($raw)[1];
        $reopened->set('data.opening_exceptions.'.$key.'.is_closed',false)
            ->set('data.opening_exceptions.'.$key.'.intervals',[['opens'=>'11:00','closes'=>'15:00']])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame($actual,$store->fresh()->opening_exceptions);
    }

    public function test_shop_creation_links_legacy_warehouse_at_exactly_the_same_building(): void
    {
        $site = $this->site();
        $warehouse = Warehouse::create(['name' => 'Липецк', 'external_id' => 'LP00001',
            'address_external_id' => $site->address_external_id, 'address_snapshot' => $site->address_snapshot,
            'address' => $site->address, 'latitude' => 52.61, 'longitude' => 39.62]);
        Livewire::test(CreateStore::class)->fillForm([
            'name' => 'Мебельный рай', 'slug' => 'mebelnyi-rai', 'phone' => '8 (800) 222-85-86',
            'store_stock_mode' => 'warehouse', 'warehouse_id' => $warehouse->id, 'physical_site_id' => $site->id,
        ])->call('create')->assertHasNoFormErrors();
        $store = Store::where('slug', 'mebelnyi-rai')->firstOrFail();
        $this->assertSame($site->id, $warehouse->fresh()->physical_site_id);
        $this->assertSame($warehouse->id, $store->warehouse_id);
        $this->assertSame('+78002228586', $store->phone);
        $this->assertSame('LP00001', $warehouse->fresh()->external_id);
        $this->assertEquals(52.61, $warehouse->fresh()->latitude);
        $this->assertSame(1, Warehouse::count());
        Http::assertNothingSent();
    }

    public function test_different_legacy_address_shows_a_field_error_and_does_not_move_the_warehouse(): void
    {
        $site = $this->site();
        $warehouse = Warehouse::create(['name' => 'Другой склад', 'address_external_id' => '123',
            'address_snapshot' => ['selectionId' => '123::11']]);
        $page = Livewire::test(CreateStore::class)->fillForm([
            'name' => 'Магазин', 'slug' => 'wrong-address', 'phone' => '+79000000000',
            'store_stock_mode' => 'warehouse', 'warehouse_id' => $warehouse->id, 'physical_site_id' => $site->id,
        ])->call('create')->assertHasFormErrors(['warehouse_id']);
        $this->assertArrayHasKey('data.warehouse_id', $page->instance()->getErrorBag()->toArray());
        $this->assertNull($warehouse->fresh()->physical_site_id);
        $this->assertSame(0, Store::count());
    }

    public function test_failed_store_insert_rolls_back_the_legacy_warehouse_link(): void
    {
        $site = $this->site();
        $warehouse = Warehouse::create(['name' => 'Склад', 'address_external_id' => $site->address_external_id,
            'address_snapshot' => $site->address_snapshot]);
        Store::creating(fn () => throw new \RuntimeException('test insert failure'));
        try {
            Livewire::test(CreateStore::class)->fillForm([
                'name' => 'Магазин', 'slug' => 'failed-insert', 'phone' => '+79000000000',
                'store_stock_mode' => 'warehouse', 'warehouse_id' => $warehouse->id, 'physical_site_id' => $site->id,
            ])->call('create');
            $this->fail('Insert must fail');
        } catch (\RuntimeException $exception) {
            $this->assertSame('test insert failure', $exception->getMessage());
        }
        $this->assertNull($warehouse->fresh()->physical_site_id);
        $this->assertSame(0, Store::count());
    }
}
