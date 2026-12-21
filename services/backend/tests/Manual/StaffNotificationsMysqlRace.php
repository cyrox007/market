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
    [, $phase, $subject] = $argv;
    echo "ready\n";
    if (trim((string) fgets(STDIN)) !== 'go') {
        exit(1);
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
    $inputs = [new \Symfony\Component\Process\InputStream(), new \Symfony\Component\Process\InputStream()];
    $workers = [];
    try {
        foreach ($inputs as $input) {
            $worker = new Process([PHP_BINARY, __FILE__, $phase, $subject], env: $env);
            $worker->setInput($input)->setTimeout(20)->start();
            $workers[] = $worker;
        }
        foreach ($workers as $worker) {
            if (! $worker->waitUntil(static fn ($type, $buffer) => str_contains($buffer, 'ready'))) {
                throw new RuntimeException($worker->getErrorOutput());
            }
        }
        foreach ($inputs as $input) {
            $input->write("go\n");
            $input->close();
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
