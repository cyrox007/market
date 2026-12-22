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
        $raw = $event->getRawOriginal('registered_at') ?? $event->getRawOriginal('created_at');

        return $raw !== null ? CarbonImmutable::parse($raw, 'UTC') : null;
    }
}
