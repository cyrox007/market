<?php

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\DeliveryChannel;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\Feature\Services\StaffFixtureEvent;

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../Feature/Services/StaffNotificationsTest.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Laravel CLI по умолчанию отрисовывает исключение, но не гарантирует exit(1) у standalone-скрипта.
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.': '.$failure->getMessage().PHP_EOL);
    exit(1);
});

if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci') {
    throw new RuntimeException('Конкурентный профиль требует изолированную MySQL activity_audit_ci.');
}

final class MysqlRaceChannel implements DeliveryChannel
{
    public function name(): string { return 'fixture'; }

    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        $path = getenv('STAFF_NOTIFICATION_RACE_LOG');
        if (! $path || file_put_contents($path, $deliveryKey.PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Не удалось записать тестовый счётчик доставки.');
        }
        usleep(300000);
    }
}

$service = new StaffNotifications(new Registry(['test.created' => StaffFixtureEvent::class], ['fixture' => MysqlRaceChannel::class]));
if (isset($argv[1])) {
    [, $phase, $subject, $barrier, $index] = $argv;
    if (! touch($barrier.'.'.$index.'.ready')) {
        throw new RuntimeException('Не удалось зарегистрировать процесс у барьера.');
    }

    $deadline = microtime(true) + 10;
    while (! is_file($barrier.'.go')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Барьер не открыт.');
        }
        usleep(10000);
        clearstatcache();
    }
    if ($phase === 'register') {
        DB::transaction(function () use ($service, $subject): void {
            $service->register('test.created', $subject, ['id' => 135]);
            usleep(300000);
        });
    } elseif ($phase === 'deliver') {
        $service->processDelivery((int) $subject);
    } else {
        $service->processEvent((int) $subject);
    }

    exit(0);
}

$check = static function (bool $result, string $message): void {
    if (! $result) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
};

$parallel = static function (string $phase, string $subject, array $env = []): void {
    $barrier = tempnam(sys_get_temp_dir(), 'n01-barrier-');
    if ($barrier === false) {
        throw new RuntimeException('Не удалось создать барьер тестовых процессов.');
    }
    $workers = [];
    try {
        foreach ([0, 1] as $index) {
            $worker = new Process([PHP_BINARY, __FILE__, $phase, $subject, $barrier, (string) $index], env: $env);
            $worker->setTimeout(20)->start();
            $workers[] = $worker;
        }

        $deadline = microtime(true) + 10;
        while (! is_file($barrier.'.0.ready') || ! is_file($barrier.'.1.ready')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Оба процесса не достигли барьера: '.implode(' ', array_map(
                    static fn (Process $worker): string => $worker->getErrorOutput(),
                    $workers,
                )));
            }
            foreach ($workers as $worker) {
                if (! $worker->isRunning()) {
                    throw new RuntimeException('Процесс не достиг барьера: '.$worker->getErrorOutput());
                }
            }
            usleep(10000);
            clearstatcache();
        }
        if (! touch($barrier.'.go')) {
            throw new RuntimeException('Не удалось открыть барьер.');
        }

        foreach ($workers as $worker) {
            if ($worker->wait() !== 0) {
                throw new RuntimeException($worker->getErrorOutput());
            }
        }
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
        foreach ([$barrier, $barrier.'.go', $barrier.'.0.ready', $barrier.'.1.ready'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
};

$user = User::factory()->create()->assignRole(Role::findOrCreate('manager', 'web'));
$subject = bin2hex(random_bytes(6));
$key = 'test.created:'.$subject;
$path = tempnam(sys_get_temp_dir(), 'n01-race-');
if ($path === false) {
    throw new RuntimeException('Не создан временный счётчик доставки.');
}
try {
    // Изолированный профиль: проверить DDL поверх уже существующего пользователя.
    $check(StaffNotificationEvent::count() === 0, 'Старт миграционного прогона без данных N01');
    $migration = require database_path('migrations/2026_12_21_130000_create_staff_notification_core.php');
    $migration->down();
    $check(User::find($user->id)?->is($user) === true, 'Откат N01 не затрагивает пользователя старой схемы');
    $migration->up();
    $check(User::find($user->id)?->hasRole('manager') === true, 'Обновление заполненной схемы сохраняет пользователя и роль');
    $parallel('register', $subject);
    $check(StaffNotificationEvent::where('event_key', $key)->count() === 1, 'T04: конкурентная регистрация сохраняет одну запись');
    $event = StaffNotificationEvent::where('event_key', $key)->firstOrFail();
    $parallel('process', (string) $event->id);
    $notification = $user->notifications()->where('staff_event_id', $event->id)->sole();
    $check($event->fresh()->processed_at !== null && StaffNotificationDelivery::where('notification_id', $notification->id)->count() === 1,
        'T16: параллельные обработчики сохраняют одно уведомление и одну доставку');
    $delivery = StaffNotificationDelivery::where('notification_id', $notification->id)->sole();
    $parallel('deliver', (string) $delivery->id, ['STAFF_NOTIFICATION_RACE_LOG' => $path]);
    $check(file($path, FILE_IGNORE_NEW_LINES) === [$notification->id.':fixture'],
        'T16: параллельная доставка один раз вызывает синтетический адаптер');
    $check($app->make(Kernel::class)->call('migrate', ['--force' => true]) === 0
        && User::find($user->id) !== null
        && StaffNotificationEvent::find($event->id) !== null
        && $notification->fresh() !== null, 'T18: повтор миграций не повреждает пользователя и записи');
    $check(StaffNotificationDelivery::where('notification_id', $notification->id)->whereNotNull('sent_at')->count() === 1,
        'Восстановление обрабатывает постоянную запись доставки');
} finally {
    unlink($path);
    StaffNotificationEvent::where('event_key', $key)->delete();
    $user->delete();
}

echo "N01_MYSQL_RACE_PASS\n";
