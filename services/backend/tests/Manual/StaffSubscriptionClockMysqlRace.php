<?php

use App\Models\StaffNotificationEvent;
use App\Models\StaffNotificationPreference;
use App\Models\User;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotificationClock;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\StaffNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N05_CLOCK_FAIL '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci'
    || ! in_array(DB::connection()->getConfig('host'), ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Регрессия требует изолированную MySQL activity_audit_ci.');
}

/** Синтетический тип с одним получателем и без внешнего канала. */
final class SubscriptionClockEvent implements EventType
{
    public const CODE = 'n05-clock.test';

    public function code(): string { return self::CODE; }

    public function definition(): array
    {
        return ['title' => 'Тест часов БД', 'description' => 'Синтетическое событие', 'category' => 'Тест',
            'channels' => [], 'inbox' => true];
    }

    public function payload(array $input): array { return ['user_id' => (int) $input['user_id']]; }
    public function recipients(array $payload): iterable { return User::query()->whereKey($payload['user_id'])->get(); }
    public function allows(User $user, array $payload): bool { return (int) $user->id === $payload['user_id']; }
    public function message(array $payload): array { return ['title' => 'Тест', 'body' => 'Тест']; }
}

$service = new StaffNotifications(new Registry([SubscriptionClockEvent::CODE => SubscriptionClockEvent::class], []));
$settings = app(StaffNotificationSubscriptions::class);
$code = SubscriptionClockEvent::CODE;
$check = static function (bool $ok, string $test): void {
    if (! $ok) {
        fwrite(STDERR, 'FAIL '.$test.PHP_EOL);
        throw new RuntimeException('Проверка часов подписки не пройдена.');
    }
    echo 'PASS '.$test.PHP_EOL;
};
$state = static fn (User $user) => StaffNotificationPreference::query()
    ->where('user_id', $user->id)->where('event_type', SubscriptionClockEvent::CODE)->where('channel', '*')->sole();
$stamp = static fn (): string => DB::selectOne('SELECT UTC_TIMESTAMP(6) AS stamp')->stamp;
$awaitAfter = static function (string $boundary) use ($stamp): void {
    $deadline = hrtime(true) + 2_000_000_000;
    do {
        if (strcmp($stamp(), $boundary) > 0) {
            return;
        }
    } while (hrtime(true) < $deadline);
    throw new RuntimeException('Часы БД не перешли границу.');
};
$awaitFile = static function (string $path, ?Process $worker = null): void {
    $deadline = hrtime(true) + 10_000_000_000;
    while (! is_file($path)) {
        if (hrtime(true) >= $deadline || ($worker && ! $worker->isRunning())) {
            throw new RuntimeException('Барьер независимых соединений не достигнут.');
        }
        usleep(10000);
        clearstatcache();
    }
};

if (isset($argv[1]) && $argv[1] !== '--baseline') {
    [, $phase, $userId, $subject, $barrier] = $argv;
    $user = User::query()->findOrFail((int) $userId);
    DB::beginTransaction();
    try {
        $value = match ($phase) {
            'event' => $service->register($code, $subject, ['user_id' => $user->id])->registered_at,
            'enable' => (function () use ($settings, $user, $code, $state): string {
                $settings->setEnabled($user, $code, true);
                return $state($user)->enabled_since;
            })(),
            default => throw new RuntimeException('Неизвестный этап теста.'),
        };
        file_put_contents($barrier.'.stamp', $value);
        touch($barrier.'.ready');
        $awaitFile($barrier.'.commit');
        DB::commit();
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    exit(0);
}

$user = User::factory()->create()->assignRole(Role::findOrCreate('editor', 'web'));
$prefix = 'n05clock-'.bin2hex(random_bytes(6));
$register = static fn (string $suffix) => DB::transaction(fn () =>
    $service->register($code, $prefix.'-'.$suffix, ['user_id' => $user->id]));
$visible = static function (StaffNotificationEvent $event) use ($user, $service): bool {
    $service->processEvent($event->id);
    return $user->notifications()->where('staff_event_id', $event->id)->exists();
};
$runIndependent = static function (string $phase, string $subject, callable $during) use ($user, $awaitFile): void {
    $barrier = tempnam(sys_get_temp_dir(), 'n05-clock-');
    if ($barrier === false) {
        throw new RuntimeException('Не создан барьер.');
    }
    $worker = new Process([PHP_BINARY, __FILE__, $phase, (string) $user->id, $subject, $barrier]);
    try {
        $worker->setTimeout(20)->start();
        $awaitFile($barrier.'.ready', $worker);
        $during(file_get_contents($barrier.'.stamp'));
        touch($barrier.'.commit');
        if ($worker->wait() !== 0) {
            throw new RuntimeException('Независимый процесс не зафиксировал транзакцию.');
        }
    } finally {
        $worker->stop();
        foreach ([$barrier, $barrier.'.ready', $barrier.'.stamp', $barrier.'.commit'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
};

$oldPhp = date_default_timezone_get();
$oldApp = config('app.timezone');
$oldSession = DB::selectOne('SELECT @@session.time_zone AS tz')->tz;
$legacyTimezone = static function (bool $baseline) use ($register, $state, $user, $settings, $code, $check, $visible): void {
    // TIMESTAMP старой схемы возвращается в часовом поясе сессии MySQL.
    // Реальное время события — UTC 03:04:04, граница — 03:04:05.123456.
    // В +05:30 та же строка читается как 08:34:04 и прежний parser ошибочно
    // принимал локальное представление за UTC. Долгий срок availability
    // устраняет влияние часов очереди на эту отдельную проверку fallback.
    date_default_timezone_set('UTC');
    config(['app.timezone' => 'UTC']);
    DB::statement("SET SESSION time_zone = '+00:00'");
    $settings->setEnabled($user, $code, true);
    $boundary = '2026-01-02 03:04:05.123456';
    $state($user)->update(['enabled_since' => $boundary]);
    $legacy = $register($baseline ? 'baseline-timestamp' : 'legacy-session-timestamp');
    $legacy->update([
        'registered_at' => null,
        'created_at' => '2026-01-02 03:04:04',
        'available_at' => now()->subDay(),
    ]);
    $check($legacy->fresh()->getRawOriginal('created_at') === '2026-01-02 03:04:04',
        'R02-T07 legacy row saved in UTC');
    DB::statement("SET SESSION time_zone = '+05:30'");
    try {
        $fresh = $legacy->fresh();
        $check($fresh->getRawOriginal('created_at') === '2026-01-02 08:34:04',
            'R02-T07 same legacy TIMESTAMP displayed in +05:30');
        $parsed = StaffNotificationClock::eventRegisteredAt($fresh);
        $check($parsed !== null, 'R02-T07 persisted legacy timestamp resolved');
        $check($parsed->format('Y-m-d H:i:s') === ($baseline ? '2026-01-02 08:34:04' : '2026-01-02 03:04:04'),
            $baseline ? 'R02 baseline erroneously parses local display as UTC' : 'R02-T07 legacy actual UTC epoch preserved');
        $check($visible($fresh) === $baseline, $baseline
            ? 'R02 baseline creates notification for missed legacy event'
            : 'R02-T07 corrected legacy epoch rejects missed event');

    } finally {
        DB::statement("SET SESSION time_zone = '+00:00'");
    }

    // Обратный сдвиг: запись новее cutoff, но отрицательная TZ сессии
    // показывала её раньше. Часы PHP тоже отличны от UTC.
    $later = $register($baseline ? 'baseline-timestamp-later' : 'legacy-session-timestamp-later');
    $later->update([
        'registered_at' => null,
        'created_at' => '2026-01-02 03:04:06',
        'available_at' => now()->subDay(),
    ]);
    date_default_timezone_set('Asia/Tokyo');
    config(['app.timezone' => 'America/New_York']);
    DB::statement("SET SESSION time_zone = '-05:30'");
    try {
        $fresh = $later->fresh();
        $check($fresh->getRawOriginal('created_at') === '2026-01-01 21:34:06',
            'R02-T07 legacy displayed in negative session TZ');
        $parsed = StaffNotificationClock::eventRegisteredAt($fresh);
        $check($parsed?->format('Y-m-d H:i:s') === ($baseline ? '2026-01-01 21:34:06' : '2026-01-02 03:04:06'),
            $baseline ? 'R02 baseline erroneously shifts later event backwards' : 'R02-T07 later UTC epoch with different PHP/session TZ');
        $check($visible($fresh) === ! $baseline, $baseline
            ? 'R02 baseline loses valid legacy notification'
            : 'R02-T07 corrected legacy epoch allows later event');
        if ($baseline) {
            echo "N05_R02_LEGACY_BASELINE_REPRODUCED\n";
        }
    } finally {
        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
        DB::statement("SET SESSION time_zone = '+00:00'");
    }
};
try {
    if (($argv[1] ?? null) === '--baseline') {
        $legacyTimezone(true);
    } else {
        foreach (['staff_notification_events' => 'registered_at', 'staff_notification_preferences' => 'enabled_since'] as $table => $column) {
            $meta = DB::selectOne('SELECT DATA_TYPE AS data_type, DATETIME_PRECISION AS precision_scale FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
            $check($meta?->data_type === 'datetime' && (int) $meta->precision_scale === 6, 'R02-T01 '.$column.' DATETIME(6)');
        }

        date_default_timezone_set('Asia/Tokyo');
        config(['app.timezone' => 'America/New_York']);
        DB::statement("SET SESSION time_zone = '+05:30'");
        $settings->setEnabled($user, $code, false);
        $before = $stamp();
        $settings->setEnabled($user, $code, true);
        $cutoff = $state($user)->enabled_since;
        $after = $stamp();
        $check(strcmp($before, $cutoff) <= 0 && strcmp($cutoff, $after) <= 0, 'R02-T03 cutoff uses UTC under distinct PHP/app/session TZ');
        $awaitAfter($cutoff);
        $before = $stamp();
        $event = $register('timezone');
        $after = $stamp();
        $registered = $event->getRawOriginal('registered_at');
        $check(strcmp($before, $registered) <= 0 && strcmp($registered, $after) <= 0
            && StaffNotificationClock::eventRegisteredAt($event)->format('Y-m-d H:i:s.u') === $registered,
            'R02-T03 registered_at parsed as UTC under distinct time zones');
        $check($register('timezone')->getRawOriginal('registered_at') === $registered, 'R02-T08 duplicate event retains timestamp');
        $awaitAfter($cutoff);
        $settings->setEnabled($user, $code, true);
        $check($state($user)->enabled_since === $cutoff, 'R02-T09 repeated true retains timestamp');

        // Устанавливаем известные микросекунды через Eloquent, затем выполняем
        // настоящую обработку отдельных событий по обе стороны границы.
        $boundary = '2026-01-02 03:04:05.123456';
        $state($user)->update(['enabled_since' => $boundary]);
        $check($state($user)->getRawOriginal('enabled_since') === $boundary, 'R02-T02 preference Eloquent roundtrip');
        foreach (['before' => ['2026-01-02 03:04:05.123455', false], 'equal' => [$boundary, false],
            'after' => ['2026-01-02 03:04:05.123457', true]] as $suffix => [$time, $expected]) {
            $event = $register($suffix);
            $event->update(['registered_at' => $time]);
            $fresh = $event->fresh();
            $check($fresh->getRawOriginal('registered_at') === $time, 'R02-T02 event Eloquent roundtrip '.$suffix);
            $check($visible($fresh) === $expected, 'R02-T04/T05/T06 '.$suffix);
        }

        date_default_timezone_set('UTC');
        config(['app.timezone' => 'UTC']);
        DB::statement("SET SESSION time_zone = '+00:00'");
        $legacy = $register('legacy-before');
        $legacy->update(['registered_at' => null, 'created_at' => '2026-01-02 03:04:04']);
        $check(! $visible($legacy->fresh()), 'R02-T07 legacy created_at before cutoff');
        $legacy = $register('legacy-after');
        $legacy->update(['registered_at' => null, 'created_at' => '2026-01-02 03:04:06']);
        $check($visible($legacy->fresh()), 'R02-T07 legacy created_at after cutoff');
        $legacyTimezone(false);
        $preferences = ['*' => ['enabled' => true, 'enabled_since' => $boundary]];
        $check(! $settings->channelAllowedForEvent($preferences, 'database', true, null),
            'R02 missing timestamp rejected when cutoff exists');
        $state($user)->update(['enabled_since' => null]);
        $check($settings->channelAllowedForEvent($settings->deliveryPreferencesForRecipient($user, $code), 'database', true, null)
            && $visible($register('no-cutoff')), 'R02 no cutoff retains default behavior');

        // SQL регистрации произошло раньше SQL включения, но COMMIT заказа позже.
        $settings->setEnabled($user, $code, false);
        $firstSubject = $prefix.'-event-sql-first';
        $runIndependent('event', $firstSubject, static function (string $registeredAt) use ($awaitAfter, $settings, $user, $code, $state, $check, $firstSubject): void {
            $awaitAfter($registeredAt);
            $settings->setEnabled($user, $code, true);
            $check(strcmp($registeredAt, $state($user)->enabled_since) < 0, 'R02-T10 event SQL first, subscription COMMIT first');
            $check(! StaffNotificationEvent::query()->where('event_key', $code.':'.$firstSubject)->exists(), 'R02-T10 event transaction still uncommitted');
        });
        $first = StaffNotificationEvent::query()->where('event_key', $code.':'.$firstSubject)->sole();
        $check(! $visible($first), 'R02-T10 old event rejected despite later COMMIT');

        // SQL включения произошло раньше SQL регистрации, но COMMIT подписки позже.
        $settings->setEnabled($user, $code, false);
        $second = null;
        $runIndependent('enable', $prefix.'-subscription-sql-first', static function (string $enabledSince) use ($awaitAfter, $register, &$second, $state, $user, $check): void {
            $awaitAfter($enabledSince);
            $second = $register('subscription-sql-first');
            $check(strcmp($second->registered_at, $enabledSince) > 0, 'R02-T10 subscription SQL first, event COMMIT first');
            $check(! $state($user)->enabled, 'R02-T10 subscription transaction still uncommitted');
        });
        $check($state($user)->enabled && $visible($second->fresh()), 'R02-T10 later event allowed although subscription COMMIT was later');

        // Миграция проверяется только на изолированной тестовой БД.
        $migration = require database_path('migrations/2026_12_22_130200_add_staff_subscription_watermarks.php');
        $eventId = $second->id;
        $preferenceId = $state($user)->id;
        $history = $user->notifications()->count();
        $migration->down();
        $check(! Schema::hasColumn('staff_notification_events', 'registered_at')
            && ! Schema::hasColumn('staff_notification_preferences', 'enabled_since'), 'R02-T11 rollback removes only watermarks');
        $migration->up();
        $check(StaffNotificationEvent::findOrFail($eventId)->registered_at === null
            && StaffNotificationPreference::findOrFail($preferenceId)->enabled_since === null
            && StaffNotificationPreference::findOrFail($preferenceId)->enabled
            && $user->notifications()->count() === $history, 'R02-T11 rows, settings and history survive rollback/up');
        echo "N05_SUBSCRIPTION_CLOCK_MYSQL_PASS\n";
    }
} finally {
    DB::statement('SET SESSION time_zone = ?', [$oldSession]);
    date_default_timezone_set($oldPhp);
    config(['app.timezone' => $oldApp]);
    StaffNotificationEvent::query()->where('type', $code)->where('event_key', 'like', $code.':'.$prefix.'-%')->delete();
    $user->delete();
}
