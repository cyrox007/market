<?php

use App\Jobs\DeliverStaffNotification;
use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\ContextualDeliveryChannel;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\MailDeliveryChannel;
use App\Services\StaffNotifications\NewOrderEvent;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/StaffMailSmokeFixture.php';
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N05_R01_DIAG '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});
configureStaffMailSmoke();

function waitR01(string $path, ?Process $worker = null, float $seconds = 8): void
{
    $deadline = microtime(true) + $seconds;
    while (! is_file($path)) {
        if ($worker && ! $worker->isRunning()) {
            throw new RuntimeException('N05-R01: процесс завершился до барьера. '.$worker->getErrorOutput());
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('N05-R01: барьер не достигнут.');
        }
        usleep(10000);
        clearstatcache();
    }
}

function pauseR01(string $barrier): void
{
    touch($barrier.'.ready');
    waitR01($barrier.'.release');
}

/** Настоящий почтовый адаптер, только контрольная пауза перед выбором канала. */
final class R01BeforeUpsertChannel implements ContextualDeliveryChannel
{
    public function name(): string { return 'mail'; }

    public function accepts(User $recipient): bool
    {
        if ((string) $recipient->id === getenv('R01_RECIPIENT')) {
            pauseR01((string) getenv('R01_BARRIER'));
        }

        return app(MailDeliveryChannel::class)->accepts($recipient);
    }

    public function prepare(StaffNotificationEvent $event, User $recipient, EventType $type): ?array
    {
        return app(MailDeliveryChannel::class)->prepare($event, $recipient, $type);
    }

    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        app(MailDeliveryChannel::class)->send($recipient, $message, $deliveryKey);
    }
}

if (($argv[1] ?? '') === 'worker') {
    [, , $mode, $subject, $barrier, $channel, $flag] = $argv;
    $service = app(StaffNotifications::class);
    if ($mode === 'mutation') {
        // Маркер ставится непосредственно перед SQL владельца, не до bootstrap.
        DB::connection()->beforeExecuting(static function ($sql) use ($barrier): void {
            $sql = strtolower($sql);
            if (str_contains($sql, 'users') && str_contains($sql, 'for update')) {
                touch($barrier.'.attempt');
            }
        });
        $user = User::query()->findOrFail((int) $subject);
        $subscriptions = app(StaffNotificationSubscriptions::class);
        if ($channel === '*') {
            $subscriptions->setEnabled($user, 'order.created', $flag === '1');
        } else {
            $subscriptions->setChannelEnabled($user, 'order.created', $channel, $flag === '1');
        }
        touch($barrier.'.done');
    } elseif (in_array($mode, ['before', 'after', 'upsert', 'event'], true)) {
        if ($mode === 'upsert') {
            putenv('R01_BARRIER='.$barrier);
            putenv('R01_RECIPIENT='.$channel);
            $service = new StaffNotifications(new Registry(['order.created' => NewOrderEvent::class], ['mail' => R01BeforeUpsertChannel::class]));
        } elseif ($mode !== 'event') {
            $paused = false;
            DB::listen(static function (QueryExecuted $query) use ($mode, $barrier, &$paused): void {
                $sql = strtolower($query->sql);
                $matches = $mode === 'before'
                    ? str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'from `orders`')
                        && ! str_contains($sql, 'for update') && ! str_contains($sql, 'for share') && ! str_contains($sql, 'lock in share mode')
                        && $query->connection->transactionLevel() > 0
                    : str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'staff_notification_preferences');
                if (! $paused && $matches) {
                    $paused = true;
                    pauseR01($barrier);
                }
            });
        }
        if ($mode === 'before' && strtoupper((string) DB::scalar('SELECT @@transaction_isolation')) !== 'REPEATABLE-READ') {
            throw new RuntimeException('N05-R01: профиль требует REPEATABLE READ.');
        }
        $service->processEvent((int) $subject);
    } elseif (in_array($mode, ['begin-baseline', 'begin-send'], true)) {
        $paused = false;
        DB::listen(static function (QueryExecuted $query) use ($barrier, &$paused): void {
            $sql = strtolower($query->sql);
            if (! $paused && str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'staff_notification_preferences')) {
                $paused = true;
                pauseR01($barrier);
            }
        });
        if ($mode === 'begin-baseline') {
            $token = $service->claimDelivery((int) $subject);
            if (! $token || $service->beginDelivery((int) $subject, $token) === null) {
                throw new RuntimeException('N05-R01 baseline: начало старой доставки не воспроизведено.');
            }
        } else {
            $service->processDelivery((int) $subject);
        }
    } elseif ($mode === 'lease') {
        $token = $service->claimDelivery((int) $subject);
        if ($token === null) {
            throw new RuntimeException('N05-R01: lease не получен.');
        }
        pauseR01($barrier);
        if ($service->beginDelivery((int) $subject, $token) !== null) {
            throw new RuntimeException('N05-R01: отключённая доставка началась.');
        }
    } elseif ($mode === 'queued-job') {
        $job = app('queue')->connection('database')->pop('n05-r01');
        if (! $job) throw new RuntimeException('N05-R01: queued job absent.');
        $job->fire();
    } else {
        if ($mode === 'epoch') {
            config(['staff_notifications.mail_activation_id' => '223e4567-e89b-42d3-a456-426614174000']);
        }
        (new DeliverStaffNotification((int) $subject))->handle($service);
    }
    exit(0);
}

$processes = [];
$paths = [];
$spawn = static function (string $mode, int $subject, string $barrier = '', string $channel = '', bool $enabled = false) use (&$processes): Process {
    $worker = new Process([PHP_BINARY, __FILE__, 'worker', $mode, (string) $subject, $barrier, $channel, $enabled ? '1' : '0']);
    $worker->setTimeout(20)->start();
    $processes[] = $worker;

    return $worker;
};
$barrier = static function () use (&$paths): string {
    $path = tempnam(sys_get_temp_dir(), 'n05-r01-');
    if (! $path) {
        throw new RuntimeException('N05-R01: temp barrier.');
    }
    $paths[] = $path;

    return $path;
};
$check = static function (bool $ok, string $label): void {
    if (! $ok) {
        fwrite(STDERR, 'FAIL N05-R01: '.$label.PHP_EOL);
        throw new RuntimeException('N05-R01: assertion failed.');
    }
    echo 'PASS N05-R01: '.$label.PHP_EOL;
};
$staff = static function (string $email): User {
    $user = User::factory()->create(['email' => $email]);
    $user->assignRole(Role::findOrCreate('viewer', 'web'));
    foreach (['viewAny orders', 'view orders', 'update orders'] as $name) {
        $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }
    return $user;
};
$a = $staff('n04-smtp-smoke@example.test');
$b = $staff('n05-r01-other@example.test');
$service = app(StaffNotifications::class);
$events = [];
$orders = [];
$register = static function () use ($a, $service, &$events, &$orders): StaffNotificationEvent {
    // Не полагаемся на случайное несовпадение микросекунд после включения.
    // Дожидаемся строго более позднего значения тех же часов БД, без sleep.
    $since = \App\Models\StaffNotificationPreference::query()->where('user_id', $a->id)->max('enabled_since');
    if ($since !== null) {
        $deadline = microtime(true) + 2;
        while (! (bool) DB::scalar('SELECT UTC_TIMESTAMP(6) > ?', [$since])) {
            if (microtime(true) >= $deadline) throw new RuntimeException('N05-R01: часы БД не достигли следующей границы.');
        }
    }
    $order = Order::factory()->create([
        'contact_name' => 'N04BUYERSECRET', 'contact_email' => 'n04-private-buyer@example.test',
        'contact_phone' => '+79991234567', 'comment' => 'N04COMMENTSECRET',
    ]);
    $orders[] = $order;
    $event = DB::transaction(fn () => $service->register('order.created', (string) $order->id, ['order_id' => $order->id]));
    $events[] = $event;

    return $event;
};
$notification = static fn (User $user, StaffNotificationEvent $event) => $user->notifications()->where('staff_event_id', $event->id)->first();
$delivery = static fn (User $user, StaffNotificationEvent $event) => StaffNotificationDelivery::query()
    ->where('notification_id', $notification($user, $event)?->id)->where('channel', 'mail')->first();
$mutate = static function (User $user, string $channel, bool $enabled) use ($spawn, $barrier): void {
    $path = $barrier();
    $worker = $spawn('mutation', $user->id, $path, $channel, $enabled);
    if ($worker->wait() !== 0 || ! is_file($path.'.done')) {
        throw new RuntimeException('N05-R01: mutation failed. '.$worker->getErrorOutput());
    }
};
$processEvent = static function (StaffNotificationEvent $event) use ($spawn, $check): void {
    $worker = $spawn('event', $event->id);
    if ($worker->wait() !== 0) {
        throw new RuntimeException('N05-R01: worker failed.');
    }
    $check($event->fresh()->processed_at !== null, 'событие обработано');
};
$run = static function (Process $worker): void {
    if ($worker->wait() !== 0) {
        throw new RuntimeException('N05-R01: worker failed. '.$worker->getErrorOutput());
    }
};
$interleave = static function (string $phase, StaffNotificationEvent|StaffNotificationDelivery $subject, bool $blocked) use ($a, $spawn, $barrier, $check, $run): void {
    $eventPath = $barrier();
    $mutationPath = $barrier();
    $worker = $spawn($phase, $subject->id, $eventPath, (string) $a->id);
    waitR01($eventPath.'.ready', $worker);
    $mutation = $spawn('mutation', $a->id, $mutationPath, '*', false);
    waitR01($mutationPath.'.attempt', $mutation);
    try {
        if ($blocked) {
            // Отрицательное ожидание начинается после попытки реального SQL.
            $deadline = microtime(true) + 0.5;
            while (microtime(true) < $deadline && $mutation->isRunning()) {
                usleep(10000);
            }
            $check($mutation->isRunning() && ! is_file($mutationPath.'.done'), $phase.': запись ждёт блокировку владельца');
        } else {
            $run($mutation);
            $check(is_file($mutationPath.'.done'), $phase.': отключение подтверждено до продолжения воркера');
        }
    } finally {
        touch($eventPath.'.release');
    }
    $run($worker);
    if ($blocked) {
        $run($mutation);
        $check(is_file($mutationPath.'.done'), $phase.': отключение завершено после освобождения блокировки');
    }
    if ($subject instanceof StaffNotificationEvent) {
        $check($subject->fresh()->processed_at !== null, $phase.': обработка завершилась без deadlock');
    }
};

try {
    if (($argv[1] ?? '') === '--baseline') {
        $event = $register();
        $interleave('after', $event, false);
        $check($notification($a, $event) !== null, 'baseline: устаревшие настройки создали уведомление после подтверждённого отключения');
        $mutate($a, '*', true);
        $beginEvent = $register();
        $processEvent($beginEvent);
        $begin = $delivery($a, $beginEvent);
        $check($begin !== null, 'baseline: запись доставки создана');
        $interleave('begin-baseline', $begin, false);
        $check($begin->fresh()->attempt_started_at !== null && $begin->fresh()->lease_token !== null && ! $begin->fresh()->sent_at,
            'baseline: started_at установлен после подтверждённого отключения, SMTP не вызван');
        echo "N05_R01_BASELINE_REPRODUCED\n";
        return;
    }
    $event = $register();
    $interleave('before', $event, false);
    $check(! $notification($a, $event) && $notification($b, $event) !== null, 'R01-T01: отключение до чтения; другой сотрудник не затронут');

    foreach (['after' => 'R01-T02', 'upsert' => 'R01-T03'] as $phase => $label) {
        $mutate($a, '*', true);
        $event = $register();
        $interleave($phase, $event, true);
        $check($notification($a, $event) !== null, $label.': уже начатая операция завершена до отключения');
        $pending = $delivery($a, $event);
        $check($pending !== null, $label.': создана постоянная запись доставки');
        $run($spawn('job', $pending->id));
        $check($pending->fresh()->skipped_at !== null && ! $pending->fresh()->sent_at, 'R01-T04: отключение после формирования исключает внешнюю отправку');
    }

    $mutate($a, '*', true);
    $event = $register();
    $processEvent($event);
    $queued = $delivery($a, $event);
    $check($queued !== null, 'постоянная запись очереди');
    app('queue')->connection('database')->push(new DeliverStaffNotification($queued->id), '', 'n05-r01');
    $check(DB::table('jobs')->where('queue', 'n05-r01')->count() === 1, 'реальное задание database queue поставлено');
    $mutate($a, 'mail', false);
    $run($spawn('queued-job', $queued->id));
    $check(DB::table('jobs')->where('queue', 'n05-r01')->count() === 0, 'задание очереди извлечено и обработано');
    $check($queued->fresh()->skipped_at !== null && $notification($a, $event) !== null, 'R01-T05: выключен Email до вызова задания, история сохранена');

    $mutate($a, 'mail', true);
    $event = $register();
    $processEvent($event);
    $leased = $delivery($a, $event);
    $path = $barrier();
    $worker = $spawn('lease', $leased->id, $path);
    waitR01($path.'.ready', $worker);
    try {
        $check($leased->fresh()->lease_token !== null && $leased->fresh()->attempt_started_at === null, 'lease получен, SMTP не начат');
        $mutate($a, 'mail', false);
    } finally { touch($path.'.release'); }
    $run($worker);
    $check($leased->fresh()->skipped_at !== null && $leased->fresh()->lease_token === null, 'R01-T06: отключение после lease, до begin');

    $mutate($a, '*', false);
    $missed = $register();
    $mutate($a, '*', true);
    $processEvent($missed);
    $check(! $notification($a, $missed) && $notification($b, $missed) !== null, 'R01-T08: пропущенное событие не восстановлено');

    $mutate($a, 'mail', true);
    $old = $register();
    $processEvent($old);
    $pending = $delivery($a, $old);
    $mutate($a, 'mail', false);
    $mutate($a, 'mail', true);
    $run($spawn('job', $pending->id));
    $check($pending->fresh()->skipped_at !== null, 'R01-T09: выключение и повторное включение не восстанавливает старую доставку');
    $mutate($a, 'mail', false);
    $missedMail = $register();
    $mutate($a, 'mail', true);
    $processEvent($missedMail);
    $check($notification($a, $missedMail) !== null && ! $delivery($a, $missedMail) && $delivery($b, $missedMail) !== null,
        'R01-T10: пропущен только канал выбранного сотрудника, остальные независимы');

    $mutate($a, 'mail', true);
    $beginEvent = $register();
    $processEvent($beginEvent);
    $begin = $delivery($a, $beginEvent);
    $check($begin !== null, 'граница начала: запись доставки создана');
    $beginCapture = (string) getenv('STAFF_MAIL_SMOKE_CAPTURE');
    $beforeCount = count(file($beginCapture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    $interleave('begin-send', $begin, true);
    $check($begin->fresh()->sent_at !== null && ! $begin->fresh()->uncertain_at, 'граница begin: SMTP подтверждён после сериализации отключения');
    $run($spawn('job', $begin->id));
    $check(count(file($beginCapture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === $beforeCount + 1,
        'граница begin: подтверждённое письмо не повторено');

    $smtp = (string) getenv('STAFF_SUBSCRIPTION_SMTP_BARRIER');
    $capture = (string) getenv('STAFF_MAIL_SMOKE_CAPTURE');
    $check($smtp !== '' && is_file($capture), 'изолированный SMTP barrier');
    // Предыдущий N04-профиль использовал тот же sink. Сбрасываем только
    // безопасный счётчик после его окончания, затем включаем паузу N05.
    file_put_contents($capture, '');
    // Предыдущая проверка выключила событие целиком; для новых событий
    // явно начинаем новый период глобальной подписки.
    $mutate($a, '*', true);
    touch($smtp.'.armed');
    $terminal = [];
    foreach ([false, true] as $drop) {
        $mutate($a, 'mail', true);
        $event = $register();
        $processEvent($event);
        $outgoing = $delivery($a, $event);
        $check($outgoing !== null, 'событие после повторного включения формирует Email');
        foreach (['.ready', '.release', '.drop'] as $suffix) {
            if (is_file($smtp.$suffix)) unlink($smtp.$suffix);
        }
        if ($drop) touch($smtp.'.drop');
        $worker = $spawn('job', $outgoing->id);
        waitR01($smtp.'.ready', $worker);
        try {
            $check($outgoing->fresh()->attempt_started_at !== null && ! $outgoing->fresh()->sent_at, 'SMTP DATA принят до финального ACK');
            $mutate($a, 'mail', false);
            $check($outgoing->fresh()->lease_token !== null && $worker->isRunning(), 'отключение завершилось, уже начатый SMTP продолжает работу');
        } finally { touch($smtp.'.release'); }
        $run($worker);
        $fresh = $outgoing->fresh();
        $check($drop ? $fresh->uncertain_at !== null && $fresh->failed_at !== null && ! $fresh->sent_at
            : $fresh->sent_at !== null && ! $fresh->uncertain_at, 'R01-T07/T11: SMTP '.($drop ? 'без ACK, карантин' : 'подтверждён'));
        $terminal[] = [$outgoing->id, $fresh->getRawOriginal()];
    }
    $mutate($a, 'mail', true);
    foreach ($terminal as [$id, $snapshot]) {
        $run($spawn('job', $id));
        $run($spawn('epoch', $id));
        $check(StaffNotificationDelivery::findOrFail($id)->getRawOriginal() === $snapshot, 'R01-T11/T12: sent/uncertain неизменны после включения и смены эпохи');
    }
    if (is_file($smtp.'.armed')) unlink($smtp.'.armed');
    $check(count(file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === 2, 'один DATA на каждую начатую попытку, без повторов');

    $event = $register();
    $processEvent($event);
    $inactive = $delivery($a, $event);
    $run($spawn('epoch', $inactive->id));
    $check($inactive->fresh()->skipped_at !== null && ! $inactive->fresh()->sent_at, 'R01-T12: старое письмо не отправлено в новой эпохе');
    echo "N05_R01_MYSQL_BOUNDARIES_PASS\n";
} finally {
    if (isset($smtp) && is_file($smtp.'.armed')) unlink($smtp.'.armed');
    foreach ($processes as $worker) $worker->stop();
    foreach ($paths as $path) {
        foreach (['', '.ready', '.release', '.attempt', '.done'] as $suffix) {
            if (is_file($path.$suffix)) unlink($path.$suffix);
        }
    }
    foreach ($events as $event) $event->delete();
    foreach ($orders as $order) $order->delete();
    $a->delete();
    $b->delete();
}
