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
        // Public holiday exceptions are not available in the existing model:
        // the configured Friday still applies; no invented closure.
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
