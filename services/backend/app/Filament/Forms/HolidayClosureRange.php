<?php

namespace App\Filament\Forms;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Date-only editor operation. Returns only new rows; existing exceptions stay untouched. */
final class HolidayClosureRange
{
    public const MAX_DATES = 366;

    /** @return array{rows: list<array{date: string, is_closed: bool, intervals: array}>, skipped: int} */
    public static function additions(array $existing, string $from, string $until): array
    {
        $start = self::date($from);
        $end = self::date($until);
        if ($end < $start) {
            throw new InvalidArgumentException('Конец периода не может быть раньше начала.');
        }
        $days = (int) $start->diff($end)->format('%a') + 1;
        if ($days > self::MAX_DATES) {
            throw new InvalidArgumentException('Период не может быть длиннее 366 календарных дней.');
        }
        $known = array_fill_keys(array_filter(array_column($existing, 'date'), 'is_string'), true);
        $rows = [];
        $skipped = 0;
        for ($offset = 0; $offset < $days; $offset++) {
            $date = $start->modify('+'.$offset.' days')->format('Y-m-d');
            if (isset($known[$date])) {
                $skipped++;
                continue;
            }
            $rows[] = ['date'=>$date, 'is_closed'=>true, 'intervals'=>[]];
        }
        if (count($existing) + count($rows) > self::MAX_DATES) {
            throw new InvalidArgumentException('Вместе с уже добавленными датами допускается не более 366 исключений. Ничего не изменено.');
        }
        return ['rows'=>$rows, 'skipped'=>$skipped];
    }

    private static function date(string $value): DateTimeImmutable
    {
        if (! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Укажите корректные даты начала и окончания.');
        }
        // Calendar date arithmetic only. No timezone conversion or DST shift.
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
