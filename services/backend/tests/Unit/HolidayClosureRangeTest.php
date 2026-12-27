<?php

namespace Tests\Unit;

use App\Filament\Forms\HolidayClosureRange;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class HolidayClosureRangeTest extends TestCase
{
    public function test_inclusive_dates_ignore_existing_even_when_special_hours_are_open(): void
    {
        $existing = ['original'=>['date'=>'2027-01-01','is_closed'=>false,'intervals'=>[['opens'=>'10:00','closes'=>'14:00']]]];
        $result = HolidayClosureRange::additions($existing,'2026-12-31','2027-01-02');
        $this->assertSame(1,$result['skipped']);
        $this->assertSame([['date'=>'2026-12-31','is_closed'=>true,'intervals'=>[]],['date'=>'2027-01-02','is_closed'=>true,'intervals'=>[]]],$result['rows']);
        $this->assertFalse($existing['original']['is_closed']);
        $this->assertSame(['rows'=>[],'skipped'=>1],HolidayClosureRange::additions($existing,'2027-01-01','2027-01-01'));
    }

    public function test_date_only_arithmetic_and_inclusive_leap_year_limit(): void
    {
        $rows = HolidayClosureRange::additions([], '2028-01-01','2028-12-31')['rows'];
        $this->assertCount(366,$rows);
        $this->assertSame('2028-02-29',$rows[59]['date']);
        $this->assertSame('2028-12-31',$rows[365]['date']);
        $this->assertSame(['2027-03-27','2027-03-28','2027-03-29'],array_column(HolidayClosureRange::additions([], '2027-03-27','2027-03-29')['rows'],'date'));
        $this->expectException(InvalidArgumentException::class);
        HolidayClosureRange::additions([], '2028-01-01','2029-01-01');
    }

    public function test_total_capacity_rejects_all_new_rows_instead_of_truncating(): void
    {
        $rows = HolidayClosureRange::additions([], '2028-01-01','2028-12-31')['rows'];
        $result=HolidayClosureRange::additions($rows, '2028-12-31','2028-12-31');
        $this->assertSame(['rows'=>[],'skipped'=>1],$result);
        $this->expectException(InvalidArgumentException::class);
        HolidayClosureRange::additions($rows, '2028-12-31','2029-01-01');
    }

    public function test_malformed_impossible_and_reversed_dates_are_rejected(): void
    {
        foreach ([['2027-02-29','2027-03-01'],['2027-1-01','2027-01-02'],['2027-01-03','2027-01-01'],['0000-01-01','0001-01-01']] as [$from,$until]) {
            try {
                HolidayClosureRange::additions([], $from,$until);
                $this->fail('Invalid range accepted');
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('',$exception->getMessage());
            }
        }
    }
}
