<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/** Метки регистрации и повторной подписки берём с одних часов базы данных. */
final class StaffNotificationClock
{
    public static function databaseTimestamp(): Expression
    {
        return DB::raw(match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => 'UTC_TIMESTAMP(6)',
            'sqlite' => "strftime('%Y-%m-%d %H:%M:%f', 'now')",
            default => 'CURRENT_TIMESTAMP',
        });
    }

    public static function eventRegisteredAt(StaffNotificationEvent $event): ?CarbonImmutable
    {
        $raw = $event->getRawOriginal('registered_at');
        if ($raw !== null) {
            return CarbonImmutable::parse($raw, 'UTC');
        }

        $legacy = $event->getRawOriginal('created_at');
        if ($legacy === null) {
            return null;
        }
        // Старый created_at — TIMESTAMP, а не DATETIME. MySQL отдаёт
        // строку в часовом поясе сессии; её нельзя считать UTC.
        // UNIX_TIMESTAMP от самого столбца восстанавливает исходное время,
        // в том числе при смене часового пояса сессии. Только для legacy.
        if (in_array($event->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            if (! $event->exists) {
                return null;
            }
            $epoch = $event->newQuery()->whereKey($event->getKey())
                ->selectRaw('UNIX_TIMESTAMP(created_at) as legacy_epoch')->first()?->legacy_epoch;

            return $epoch !== null ? CarbonImmutable::createFromTimestamp($epoch, 'UTC') : null;
        }

        // SQLite хранит прежние метки в UTC по контракту приложения.
        return CarbonImmutable::parse($legacy, 'UTC');
    }
}
