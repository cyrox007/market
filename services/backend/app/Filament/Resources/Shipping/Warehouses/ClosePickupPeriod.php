<?php

namespace App\Filament\Resources\Shipping\Warehouses;

use App\Filament\Forms\HolidayClosureRange;
use App\Models\Inventory\Warehouse;
use App\Models\User;
use App\Services\Shipping\StoreOpeningHours;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ClosePickupPeriod
{
    public static function allowed(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->isStaff() && $user->hasAnyRole(['super_admin', 'admin', 'manager'])
            && WarehouseResource::canViewAny();
    }

    /** @param list<int|string> $ids */
    public function apply(array $ids, string $from, string $until): array
    {
        abort_unless(self::allowed(), 403);
        $ids = array_values(array_unique($ids));
        if (!$ids || count($ids) > 100) {
            throw new InvalidArgumentException('Выберите от 1 до 100 складов.');
        }
        HolidayClosureRange::additions([], $from, $until);

        return DB::transaction(function () use ($ids, $from, $until): array {
            // Same row locks as the individual editor; deterministic order avoids lock inversion.
            $records = WarehouseResource::getEloquentQuery()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            if ($records->count() !== count($ids)) {
                throw new InvalidArgumentException('Состав выбранных складов изменился. Выберите склады заново.');
            }
            $planned = [];
            $result = ['updated'=>0, 'unchanged'=>0, 'added'=>0, 'skipped'=>0];
            foreach ($records as $record) {
                WarehouseResource::authorize('update', $record);
                if ($record->source_type !== 'physical' || $record->stock_mode !== 'quantity') {
                    throw new InvalidArgumentException('Выберите только физические склады с фактическими остатками. Ничего не изменено.');
                }
                if (blank($record->pickup_timezone)) {
                    throw new InvalidArgumentException('У выбранного склада «'.$record->name.'» не задан часовой пояс самовывоза. Ничего не изменено.');
                }
                try {
                    $existing = $record->pickup_opening_exceptions ?? [];
                    $range = HolidayClosureRange::additions($existing, $from, $until);
                    $next = [...$existing, ...$range['rows']];
                    app(StoreOpeningHours::class)->validate($record->pickup_opening_hours, $record->pickup_timezone, $next);
                } catch (InvalidArgumentException|ValidationException $exception) {
                    throw new InvalidArgumentException('Склад «'.$record->name.'»: '.$exception->getMessage().' Ничего не изменено.', previous: $exception);
                }
                $result['added'] += count($range['rows']);
                $result['skipped'] += $range['skipped'];
                if ($range['rows']) {
                    $planned[] = [$record, $next];
                    $result['updated']++;
                } else {
                    $result['unchanged']++;
                }
            }
            // Validate every selected record before writing any; ordinary Eloquent lifecycle remains intact.
            foreach ($planned as [$record, $next]) {
                $record->pickup_opening_exceptions = $next;
                $record->saveOrFail();
            }

            return $result;
        });
    }
}
