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
require __DIR__.'/StaffMailSmokeFixture.php';

// Laravel CLI по умолчанию отрисовывает исключение, но не гарантирует exit(1) у standalone-скрипта.
set_exception_handler(static function (Throwable $failure): never {
    // Только безопасные диагностические коды, без SQL, значений и SMTP debug.
    $cause = $failure instanceof \Illuminate\Database\QueryException ? $failure->getPrevious() : $failure;
    $info = $cause instanceof PDOException ? ($cause->errorInfo ?? []) : [];
    $sqlstate = preg_match('/^[A-Z0-9]{5}$/D', (string) ($info[0] ?? '')) ? $info[0] : 'none';
    $driver = is_int($info[1] ?? null) ? (string) $info[1] : 'none';
    fwrite(STDERR, 'N01_RACE_DIAG '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine()
        .' SQLSTATE='.$sqlstate.' driver='.$driver.PHP_EOL);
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
        $deadline = microtime(true) + 10;
        while (! is_file($path.'.probe')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('MySQL-проба не завершилась до возврата транспорта.');
            }
            usleep(10000);
            clearstatcache();
        }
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
    } elseif ($phase === 'new-order') {
        app(StaffNotifications::class)->processEvent((int) $subject);
    } elseif ($phase === 'preferences-different' || $phase === 'preferences-same') {
        $recipient = User::query()->findOrFail((int) $subject);
        $channel = $phase === 'preferences-same' ? 'mail' : ($index === '0' ? 'database' : 'mail');
        app(\App\Services\StaffNotifications\StaffNotificationSubscriptions::class)
            ->setChannelEnabled($recipient, 'order.created', $channel, $phase === 'preferences-same');
    } elseif ($phase === 'deliver-mail') {
        configureStaffMailSmoke();
        app(StaffNotifications::class)->processDelivery((int) $subject);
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

$parallel = static function (string $phase, string $subject, array $env = [], ?int $independentId = null): void {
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

        if ($phase === 'deliver') {
            $log = $env['STAFF_NOTIFICATION_RACE_LOG'];
            $deadline = microtime(true) + 10;
            while (filesize($log) === 0) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Не начался вызов синтетического канала.');
                }
                usleep(10000);
                clearstatcache();
            }

            // Проверяем с третьего соединения: строка уже зафиксирована и не заблокирована,
            // хотя транспорт первого воркера всё ещё ждёт разрешения вернуться.
            DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
            DB::transaction(static function () use ($subject): void {
                $row = StaffNotificationDelivery::query()->lockForUpdate()->findOrFail((int) $subject);
                if (! $row->attempt_started_at || $row->sent_at) {
                    throw new RuntimeException('Не зафиксирован промежуточный статус отправки.');
                }
            });
            if ($independentId !== null) {
                $otherLog = $log.'.other';
                if (! touch($otherLog.'.probe')) {
                    throw new RuntimeException('Не удалось подготовить второй тестовый канал.');
                }
                $otherWorker = new Process([PHP_BINARY, __FILE__, 'deliver', (string) $independentId, $barrier, '2'], env: [
                    'STAFF_NOTIFICATION_RACE_LOG' => $otherLog,
                ]);
                try {
                    $otherWorker->setTimeout(10)->mustRun();
                    $other = StaffNotificationDelivery::findOrFail($independentId);
                    if (! $other->sent_at || file($otherLog, FILE_IGNORE_NEW_LINES) !== [$other->notification_id.':fixture']
                        || StaffNotificationDelivery::findOrFail((int) $subject)->sent_at) {
                        throw new RuntimeException('Независимый получатель не завершился раньше медленного.');
                    }
                    echo "PASS: R02: второй получатель завершён, пока медленный канал первого не вернулся\n";
                } finally {
                    $otherWorker->stop();
                    foreach ([$otherLog, $otherLog.'.probe'] as $path) {
                        if (is_file($path)) {
                            unlink($path);
                        }
                    }
                }
            }

            if (! touch($log.'.probe')) {
                throw new RuntimeException('Не удалось завершить MySQL-пробу.');
            }
        }

        foreach ($workers as $worker) {
            if ($worker->wait() !== 0) {
                // Дочерний обработчик формирует только class/file/line/SQLSTATE.
                // Не выводим произвольный stderr и сообщение исключения.
                if (preg_match('/^N01_RACE_DIAG [A-Za-z0-9_\\\\]+ at [A-Za-z0-9_.-]+:[0-9]+ SQLSTATE=[A-Z0-9a-z]+ driver=[0-9a-z]+$/m',
                    $worker->getErrorOutput(), $diagnostic)) {
                    fwrite(STDERR, $diagnostic[0].PHP_EOL);
                }
                throw new RuntimeException('Дочерний процесс конкурентного теста завершился с ошибкой.');
            }
        }
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
        foreach ([$barrier, $barrier.'.go', $barrier.'.0.ready', $barrier.'.1.ready', $barrier.'.2.ready'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
};

$role = Role::findOrCreate('manager', 'web');
$user = User::factory()->create()->assignRole($role);
$otherUser = User::factory()->create()->assignRole($role);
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
    $leases = require database_path('migrations/2026_12_21_130200_add_staff_notification_delivery_leases.php');
    $activation = require database_path('migrations/2026_12_22_130100_add_staff_mail_activation_to_events.php');
    $watermarks = require database_path('migrations/2026_12_22_130200_add_staff_subscription_watermarks.php');
    $reasons = require database_path('migrations/2026_12_22_150000_add_staff_notification_diagnostic_reasons.php');
    $push = require database_path('migrations/2026_12_27_020000_add_staff_web_push.php');
    $push->down();
    $reasons->down();
    $watermarks->down();
    $activation->down();
    $leases->down();
    $migration->down();
    $check(User::find($user->id)?->is($user) === true, 'Откат N01 не затрагивает пользователя старой схемы');
    $migration->up();
    $leases->up();
    // Воспроизводим переход со старой схемы, где события уже существовали.
    $legacyId = DB::table('staff_notification_events')->insertGetId([
        'event_key' => 'test.created:legacy-'.$subject,
        'type' => 'test.created',
        'payload' => json_encode(['id' => 135], JSON_THROW_ON_ERROR),
        'available_at' => now(),
    ]);
    $legacyPreferenceId = DB::table('staff_notification_preferences')->insertGetId([
        'user_id' => $user->id, 'event_type' => 'order.created', 'channel' => 'mail', 'enabled' => false,
    ]);
    $activation->up();
    $watermarks->up();
    $reasons->up();
    $push->up();
    $legacy = StaffNotificationEvent::find($legacyId);
    $check(\Illuminate\Support\Facades\Schema::hasColumn('staff_notification_events', 'mail_activation_id')
        && $legacy !== null && $legacy->mail_activation_id === null
        && $legacy->event_key === 'test.created:legacy-'.$subject && $legacy->payload === ['id' => 135],
        'N04-R01: миграция заполненной схемы сохраняет событие с NULL эпохой');
    $check(\Illuminate\Support\Facades\Schema::hasColumn('staff_notification_events', 'web_push_activation_id')
        && \Illuminate\Support\Facades\Schema::hasColumn('staff_notification_deliveries', 'recipient_key')
        && $legacy->getRawOriginal('web_push_activation_id') === null,
        'N07: restored staff Push schema preserves legacy NULL epoch');
    $check($legacy->reason_code === null && $legacy->reason_at === null,
        'N06: прежняя запись сохраняется без выдуманной диагностической причины');
    $legacyPreference = \App\Models\StaffNotificationPreference::query()->findOrFail($legacyPreferenceId);
    $check(\Illuminate\Support\Facades\Schema::hasColumn('staff_notification_events', 'registered_at')
        && \Illuminate\Support\Facades\Schema::hasColumn('staff_notification_preferences', 'enabled_since')
        && $legacy->getRawOriginal('registered_at') === null
        && $legacyPreference->getRawOriginal('enabled_since') === null
        && ! $legacyPreference->enabled && $legacyPreference->user_id === $user->id
        && $legacyPreference->event_type === 'order.created' && $legacyPreference->channel === 'mail',
        'N05: миграция заполненной схемы сохраняет прежнее событие и явное отключение');
    $legacyPreference->delete();
    $legacy->delete();
    $check(User::find($user->id)?->hasRole('manager') === true, 'Обновление заполненной схемы сохраняет пользователя и роль');
    $parallel('register', $subject);
    $check(StaffNotificationEvent::where('event_key', $key)->count() === 1, 'T04: конкурентная регистрация сохраняет одну запись');
    $event = StaffNotificationEvent::where('event_key', $key)->firstOrFail();
    $parallel('process', (string) $event->id);
    $notification = $user->notifications()->where('staff_event_id', $event->id)->sole();
    $check($event->fresh()->processed_at !== null && StaffNotificationDelivery::where('notification_id', $notification->id)->count() === 1,
        'T16: параллельные обработчики сохраняют одно уведомление и одну доставку');
    $delivery = StaffNotificationDelivery::where('notification_id', $notification->id)->sole();
    $otherNotification = $otherUser->notifications()->where('staff_event_id', $event->id)->sole();
    $otherDelivery = StaffNotificationDelivery::where('notification_id', $otherNotification->id)->sole();
    $parallel('deliver', (string) $delivery->id, ['STAFF_NOTIFICATION_RACE_LOG' => $path], $otherDelivery->id);
    $check(file($path, FILE_IGNORE_NEW_LINES) === [$notification->id.':fixture'],
        'T16: параллельная доставка один раз вызывает синтетический адаптер');
    $check(is_file($path.'.probe'), 'R01: MySQL освобождает строку до завершения медленного канала');
    $check($app->make(Kernel::class)->call('migrate', ['--force' => true]) === 0
        && User::find($user->id) !== null
        && StaffNotificationEvent::find($event->id) !== null
        && $notification->fresh() !== null, 'T18: повтор миграций не повреждает пользователя и записи');
    $check(StaffNotificationDelivery::where('notification_id', $notification->id)->whereNotNull('sent_at')->count() === 1,
        'Восстановление обрабатывает постоянную запись доставки');
    $permissions = ['view orders', 'update orders'];
    foreach ($permissions as $permission) {
        \Spatie\Permission\Models\Permission::findOrCreate($permission, 'web');
    }
    $user->givePermissionTo($permissions);
    $otherUser->assignRole(Role::findOrCreate('editor', 'web'))->givePermissionTo($permissions);
    $order = \App\Models\Order\Order::factory()->create();
    $newOrder = DB::transaction(fn () => app(StaffNotifications::class)->register(
        'order.created', (string) $order->id, ['order_id' => $order->id]
    ));
    $parallel('new-order', (string) $newOrder->id);
    $check($newOrder->fresh()->processed_at !== null
        && $user->notifications()->where('staff_event_id', $newOrder->id)->count() === 1
        && $otherUser->notifications()->where('staff_event_id', $newOrder->id)->count() === 1,
        'N03: два MySQL-воркера создают по одному уведомлению сотрудникам с правами заказа');
    $newOrder->delete();

    // N04: два настоящих MySQL-воркера, один mail lease, реальный SMTP loopback.
    // N01 можно запускать отдельно, а обязательный CI N04 проверяет отдельный маркер.
    if (getenv('STAFF_MAIL_SMOKE') === '1') {
        configureStaffMailSmoke();
        [$mailOrder, $mailStaff, $mailDelivery, $mailEvent] = createStaffMailSmokeOrder();
        try {
            $parallel('deliver-mail', (string) $mailDelivery->id);
            app(StaffNotifications::class)->processDelivery($mailDelivery->id);
            $mailDelivery->refresh();
            $capture = file((string) getenv('STAFF_MAIL_SMOKE_CAPTURE'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $check(is_array($capture) && count($capture) === 1, 'N04 T18: один SMTP DATA для двух конкурирующих воркеров и повторной обработки');
            $received = json_decode($capture[0], true, 512, JSON_THROW_ON_ERROR);
            $check($mailDelivery->sent_at !== null && $mailDelivery->attempts === 1 && ! $mailDelivery->uncertain_at
                && ! $mailDelivery->failed_at && $received['accepted'] === true && $received['recipient_ok'] === true
                && $received['subject_order'] === (string) $mailOrder->number
                && $received['target'] === 'http://127.0.0.1:19845/office/orders/'.$mailOrder->id.'?staff_notification=1'
                && $received['message_id_present'] === true && $received['no_buyer_data'] === true,
                'N04: подтверждённая доставка одной постоянной записи и безопасная ссылка');
            echo "N04_SMTP_MYSQL_RACE_PASS\n";
        } finally {
            $mailEvent->delete();
            $mailOrder->delete();
            $mailStaff->delete();
        }
    }

    // N05: две независимые MySQL-сессии проходят общий барьер и изменяют
    // разные поля одного сотрудника, затем одну и ту же настройку.
    $subscriptions = app(\App\Services\StaffNotifications\StaffNotificationSubscriptions::class);
    $preferences = \App\Models\StaffNotificationPreference::query()->where('user_id', $user->id)->where('event_type', 'order.created');
    $otherPreferences = \App\Models\StaffNotificationPreference::query()->where('user_id', $otherUser->id)->where('event_type', 'order.created');
    $subscriptions->setChannelEnabled($otherUser, 'order.created', 'mail', false);
    $otherBefore = (clone $otherPreferences)->sole()->getRawOriginal();
    $parallel('preferences-different', (string) $user->id);
    $saved = (clone $preferences)->get()->keyBy('channel');
    $check($saved->count() === 2 && $saved->has('database') && $saved->has('mail')
        && ! $saved->get('database')->enabled && ! $saved->get('mail')->enabled,
        'N05 T24: два MySQL-воркера сохраняют разные каналы без потери значений');
    $parallel('preferences-same', (string) $user->id);
    $mail = (clone $preferences)->where('channel', 'mail')->sole();
    $check($mail->enabled && $mail->getRawOriginal('enabled_since') !== null
        && (clone $preferences)->count() === 2
        && ! (clone $preferences)->where('channel', 'database')->sole()->enabled,
        'N05 T25: конкурентное включение одного канала не создаёт дубликат');
    $since = $mail->getRawOriginal('enabled_since');
    $subscriptions->setChannelEnabled($user, 'order.created', 'mail', true);
    $check((clone $preferences)->where('channel', 'mail')->sole()->getRawOriginal('enabled_since') === $since
        && (clone $otherPreferences)->sole()->getRawOriginal() === $otherBefore,
        'N05: повторная запись не меняет момент включения, другой сотрудник не изменён');
    echo "N05_MYSQL_PREFERENCES_PASS\n";

} finally {
    unlink($path);
    if (is_file($path.'.probe')) {
        unlink($path.'.probe');
    }
    StaffNotificationEvent::where('event_key', $key)->delete();
    $user->delete();
    $otherUser->delete();
}

echo "N01_MYSQL_RACE_PASS\n";
