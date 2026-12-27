<?php

namespace Tests\Feature\Services;

use App\Models\Inventory\Warehouse;
use App\Models\Page\Store;
use App\Services\Shipping\PickupReadyDate;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PickupReadyDateTest extends TestCase
{
    private function hours(array $closed = [6, 7], array $intervals = [['opens'=>'09:00','closes'=>'18:00']]): array
    {
        return array_map(fn ($day) => ['day'=>$day,'is_closed'=>in_array($day,$closed,true),
            'intervals'=>in_array($day,$closed,true) ? [] : $intervals], range(1,7));
    }

    private function warehouse(array $hours, string $tz = 'Europe/Moscow'): Warehouse
    {
        return new Warehouse(['pickup_opening_hours'=>$hours,'pickup_timezone'=>$tz]);
    }

    public function test_weekend_and_after_close_and_year_boundary(): void
    {
        $service=app(PickupReadyDate::class);
        $warehouse=$this->warehouse($this->hours());
        foreach ([
            ['2026-12-25 08:00:00','2026-12-25',0],
            ['2026-12-25 17:59:59','2026-12-25',0],
            ['2026-12-25 18:00:00','2026-12-28',3],
            ['2026-12-26 12:00:00','2026-12-28',2],
            ['2026-12-27 12:00:00','2026-12-28',1],
            ['2026-12-31 18:00:00','2027-01-01',1],
        ] as [$now,$expected,$days]) {
            $this->travelTo(CarbonImmutable::parse($now,'Europe/Moscow'));
            $result=$service->forPoint($warehouse,null,false);
            $this->assertSame($expected,$result['date_min']);
            $this->assertSame($days,$result['days_min']);
        }
        // An unconfigured holiday retains its ordinary Friday schedule; no invented closure.
    }

    public function test_specific_holiday_and_special_opening_override_weekly_hours(): void
    {
        $service = app(PickupReadyDate::class);
        $warehouse = $this->warehouse($this->hours());
        $warehouse->forceFill(['pickup_opening_exceptions' => [
            ['date' => '2027-01-01', 'is_closed' => true, 'intervals' => []],
            ['date' => '2027-01-02', 'is_closed' => false, 'intervals' => [['opens' => '10:00', 'closes' => '14:00']]],
        ]]);
        $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00:00', 'Europe/Moscow'));
        $this->assertSame('2027-01-02', $service->forPoint($warehouse, null, false)['date_min']);
        $this->travelTo(CarbonImmutable::parse('2027-01-02 14:00:00', 'Europe/Moscow'));
        $this->assertSame('2027-01-04', $service->forPoint($warehouse, null, false)['date_min']);
    }

    public function test_exceptions_respect_intersection_and_unknown_following_days(): void
    {
        $service = app(PickupReadyDate::class);
        $warehouse = $this->warehouse($this->hours());
        $warehouse->pickup_opening_exceptions = [['date' => '2027-01-02', 'is_closed' => false,
            'intervals' => [['opens' => '10:00', 'closes' => '14:00']]]];
        $store = new Store(['opening_hours' => $this->hours(), 'timezone' => 'Europe/Moscow']);
        $this->travelTo(CarbonImmutable::parse('2027-01-02 12:00:00', 'Europe/Moscow'));
        $this->assertSame('2027-01-04', $service->forPoint($warehouse, $store, false)['date_min']);
        $store->opening_exceptions = [['date' => '2027-01-02', 'is_closed' => false,
            'intervals' => [['opens' => '11:00', 'closes' => '12:00'], ['opens' => '13:00', 'closes' => '14:00']]]];
        $this->assertSame('Сегодня', $service->forPoint($warehouse, $store, false)['label']);
        $warehouse->pickup_opening_hours = null;
        $this->travelTo(CarbonImmutable::parse('2027-01-02 14:00:00', 'Europe/Moscow'));
        $this->assertTrue($service->forPoint($warehouse, $store, false)['requires_confirmation']);
    }

    public function test_effective_windows_distinguish_regular_special_shortened_and_elapsed_intervals(): void
    {
        $service = app(PickupReadyDate::class);
        $warehouse = $this->warehouse($this->hours([], [['opens'=>'09:00','closes'=>'12:00'],['opens'=>'13:00','closes'=>'18:00']]));
        $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00:00','Europe/Moscow'));
        $ordinary = $service->forPoint($warehouse, null, false);
        $this->assertSame('regular', $ordinary['pickup_schedule_kind']);
        $this->assertCount(2, $ordinary['pickup_intervals']);
        $warehouse->pickup_opening_exceptions = [['date'=>'2027-01-02','is_closed'=>false,
            'intervals'=>[['opens'=>'13:00','closes'=>'15:00'],['opens'=>'10:00','closes'=>'11:00']]]];
        $short = $service->forPoint($warehouse, null, false);
        $this->assertSame('shortened', $short['pickup_schedule_kind']);
        $this->assertSame('10:00–11:00, 13:00–15:00', $service->hours($short));
        $before = $service->signature($warehouse, null, $short, false);
        $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00','Europe/Moscow'));
        $later = $service->forPoint($warehouse, null, false);
        $this->assertSame($short['date_min'], $later['date_min']);
        $this->assertSame('13:00–15:00', $service->hours($later));
        $this->assertNotSame($before, $service->signature($warehouse, null, $later, false));
        $warehouse->pickup_opening_hours = $this->hours();
        $this->assertSame('special', $service->forPoint($warehouse, null, false)['pickup_schedule_kind']);
        $warehouse->pickup_opening_exceptions = null;
        $warehouse->pickup_opening_hours = null;
        $unknown = $service->forPoint($warehouse, null, false);
        $this->assertNull($unknown['pickup_intervals']);
        $this->assertNull($unknown['pickup_schedule_kind']);
        $this->assertNull($service->hours($unknown));
    }

    public function test_exception_validation_rejects_duplicate_dates_invalid_ranges_and_missing_timezone(): void
    {
        $closed = ['date' => '2027-01-01', 'is_closed' => true, 'intervals' => []];
        foreach ([[$closed, $closed], [array_replace($closed, ['date' => '2027-02-29'])],
            [array_replace($closed, ['intervals' => [['opens' => '09:00', 'closes' => '12:00']]])],
            [array_replace($closed, ['is_closed' => false])],
            [array_replace($closed, ['is_closed' => false, 'intervals' => [['opens' => '09:00', 'closes' => '12:00'], ['opens' => '11:00', 'closes' => '14:00']]])]
        ] as $exceptions) {
            $warehouse = $this->warehouse($this->hours());
            $warehouse->name = 'Invalid synthetic';
            $warehouse->pickup_opening_exceptions = $exceptions;
            try {
                $warehouse->save();
                $this->fail('Invalid exception accepted');
            } catch (ValidationException $e) {
                $this->assertStringStartsWith('pickup_opening_exceptions', array_key_first($e->errors()));
            }
        }
        $this->expectException(ValidationException::class);
        Warehouse::create(['name' => 'No timezone', 'pickup_opening_exceptions' => [$closed]]);
    }

    public function test_store_and_warehouse_windows_intersect_and_keep_breaks(): void
    {
        $service=app(PickupReadyDate::class);
        $warehouse=$this->warehouse($this->hours([], [['opens'=>'09:00','closes'=>'12:00'],['opens'=>'14:00','closes'=>'18:00']]));
        $store=new Store(['opening_hours'=>$this->hours([], [['opens'=>'10:00','closes'=>'11:00'],['opens'=>'16:00','closes'=>'17:00']]),'timezone'=>'Europe/Moscow']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 12:30:00','Europe/Moscow'));
        $this->assertSame('Сегодня',$service->forPoint($warehouse,$store,false)['label']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 17:00:00','Europe/Moscow'));
        $this->assertSame('2026-12-28',$service->forPoint($warehouse,$store,false)['date_min']);
        $store->opening_hours=$this->hours([], [['opens'=>'12:00','closes'=>'14:00']]);
        $this->assertTrue($service->forPoint($warehouse,$store,false)['requires_confirmation']);
    }

    public function test_unknown_days_and_all_closed_and_preorder_stay_uncertain(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00','Europe/Moscow'));
        $service=app(PickupReadyDate::class);
        $partial=$this->warehouse([['day'=>1,'is_closed'=>false,'intervals'=>[['opens'=>'09:00','closes'=>'18:00']]]]);
        foreach ([$partial,$this->warehouse([]),$this->warehouse($this->hours(range(1,7)))] as $warehouse) {
            $result=$service->forPoint($warehouse,null,false);
            $this->assertNull($result['date_min']);
            $this->assertSame('Срок уточняется',$result['label']);
            $this->assertTrue($result['requires_confirmation']);
        }
        $this->assertSame('Срок поставки уточняется',$service->forPoint($partial,null,true)['label']);
        $store=new Store(['opening_hours'=>$this->hours([]),'timezone'=>'Europe/Moscow']);
        $this->assertNull($service->forPoint($partial,$store,false)['date_min']);
    }

    public function test_uses_local_timezone_and_rejects_unconfigured_or_invalid_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00','UTC'));
        $service=app(PickupReadyDate::class);
        $warehouse=$this->warehouse($this->hours([], [['opens'=>'09:00','closes'=>'18:00']]),'Asia/Yekaterinburg');
        $this->assertSame('Сегодня',$service->forPoint($warehouse,null,false)['label']);
        $this->travelTo(CarbonImmutable::parse('2026-12-27 13:00:00','UTC'));
        $this->assertSame('Завтра',$service->forPoint($warehouse,null,false)['label']);
        $store=new Store(['opening_hours'=>$this->hours([]),'timezone'=>'Europe/Moscow']);
        $this->assertTrue($service->forPoint($warehouse,$store,false)['requires_confirmation']);
        $this->expectException(ValidationException::class);
        Warehouse::create(['name'=>'Invalid synthetic','pickup_timezone'=>'Europe/Moscow',
            'pickup_opening_hours'=>[['day'=>1,'is_closed'=>false,'intervals'=>[['opens'=>'21:00','closes'=>'09:00']]]]]);
    }
}
