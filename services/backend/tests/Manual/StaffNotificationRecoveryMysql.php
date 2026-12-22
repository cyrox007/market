<?php

use App\Jobs\DeliverStaffNotification;
use App\Jobs\ProcessStaffNotificationEvent;
use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\DeliveryChannel;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\StaffNotifications;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\Exception\ProcessSignaledException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
require __DIR__.'/StaffMailSmokeFixture.php';
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N06_DIAG '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});
configureStaffMailSmoke();
if (getenv('STAFF_N06_RECOVERY_SMOKE') !== '1' || ! app()->environment('testing')
    || DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'activity_audit_ci') {
    throw new RuntimeException('N06: изолированный MySQL CI обязателен.');
}
config([
    'queue.default' => 'database', 'queue.connections.database.queue' => 'n06-recovery',
    'queue.connections.database.retry_after' => 90,
    'queue.connections.redis.queue' => 'n06-recovery',
    'database.redis.client' => 'predis', 'database.redis.default.host' => '127.0.0.1',
    'database.redis.default.port' => 6379, 'database.redis.default.password' => null,
    'cache.default' => 'database', 'cache.prefix' => 'n06-recovery:',
]);

final class N06BacklogEvent implements EventType
{
    public function code(): string { return 'n06.fixture'; }
    public function definition(): array { return ['title' => 'Тест N06', 'description' => 'Профиль', 'category' => 'Тест', 'channels' => ['fixture' => true]]; }
    public function payload(array $input): array { return ['id' => (int) $input['id']]; }
    public function recipients(array $payload): iterable { return User::query()->where('email', 'n04-smtp-smoke@example.test')->get(); }
    public function allows(User $user, array $payload): bool { return $user->email === 'n04-smtp-smoke@example.test'; }
    public function message(array $payload): array
    {
        if ($payload['id'] === 0) throw new RuntimeException('Синтетическое отравленное событие.');
        return ['title' => 'Тест N06', 'body' => 'Событие'];
    }
}
final class N06BacklogChannel implements DeliveryChannel
{
    public function name(): string { return 'fixture'; }
    public function send(User $recipient, array $message, string $deliveryKey): void
    {
        $path = (string) getenv('STAFF_N06_BACKLOG_LOG');
        if ($path === '' || file_put_contents($path, hash('sha256', $deliveryKey).PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('N06: не записан счётчик.');
        }
    }
}
config([
    'staff_notifications.events' => array_merge(config('staff_notifications.events'), ['n06.fixture' => N06BacklogEvent::class]),
    'staff_notifications.channels' => array_merge(config('staff_notifications.channels'), ['fixture' => N06BacklogChannel::class]),
]);

function n06Wait(string $path, Process $worker, float $seconds = 10): void
{
    $deadline = microtime(true) + $seconds;
    while (! is_file($path)) {
        if (! $worker->isRunning() || microtime(true) >= $deadline) {
            throw new RuntimeException('N06: worker barrier не достигнут. '.$worker->getErrorOutput());
        }
        usleep(10000);
        clearstatcache();
    }
}

if (($argv[1] ?? '') === 'worker') {
    [, , $mode, $path, $connection] = $argv;
    config(['queue.default' => $connection]);
    if ($mode === 'recover') {
        if ($path !== '') {
            touch($path.'.ready');
            $deadline = microtime(true) + 10;
            while (! is_file($path.'.release')) {
                if (microtime(true) >= $deadline) throw new RuntimeException('N06: recover barrier.');
                usleep(10000);
                clearstatcache();
            }
        }
        app(StaffNotifications::class)->recover();
        exit(0);
    }
    if ($mode === 'permanent') {
        config(['staff_notifications.mailer' => 'array']);
    } elseif ($mode === 'epoch') {
        config(['staff_notifications.mail_activation_id' => '223e4567-e89b-42d3-a456-426614174000']);
    }
    if (in_array($mode, ['claim', 'started'], true)) {
        $observed = false;
        $paused = false;
        DB::listen(static function (QueryExecuted $query) use ($mode, &$observed): void {
            $sql = strtolower($query->sql);
            if (str_starts_with(ltrim($sql), 'update') && str_contains($sql, 'staff_notification_deliveries')
                && str_contains($sql, $mode === 'claim' ? 'lease_token' : 'attempt_started_at')) {
                $observed = true;
            }
        });
        DB::connection()->beforeExecuting(static function ($query, $bindings, $connection) use ($mode, $path, &$observed, &$paused): void {
            $sql = strtolower($query);
            $matches = $mode === 'claim'
                ? str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'staff_notification_deliveries') && str_contains($sql, 'for update')
                : str_starts_with(ltrim($sql), 'select') && str_contains($sql, 'mail_events') && $connection->transactionLevel() === 0;
            if ($observed && ! $paused && $matches) {
                $paused = true;
                touch($path.'.ready');
                $deadline = microtime(true) + 10;
                while (! is_file($path.'.release')) {
                    if (microtime(true) >= $deadline) throw new RuntimeException('N06: worker barrier.');
                    usleep(10000);
                    clearstatcache();
                }
            }
        });
    }
    // Именно штатный Artisan Worker, с получением, резервированием,
    // выполнением и удалением заданий настоящего broker.
    $status = $app->make(Kernel::class)->call('queue:work', [
        'connection' => $connection, '--queue' => 'n06-recovery',
        '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--timeout' => 60,
    ]);
    exit($status);
}

$check = static function (bool $ok, string $label): void {
    if (! $ok) {
        fwrite(STDERR, 'N06_FAIL: '.$label.PHP_EOL);
        throw new RuntimeException('N06 assertion failed.');
    }
    echo 'PASS N06: '.$label.PHP_EOL;
};
$workers = [];
$paths = [];
$events = [];
$orders = [];
$barrier = static function () use (&$paths): string {
    $path = tempnam(sys_get_temp_dir(), 'n06-');
    if (! $path) throw new RuntimeException('N06 temp barrier.');
    $paths[] = $path;
    return $path;
};
$spawn = static function (string $mode = 'drain', string $path = '', string $connection = 'database') use (&$workers): Process {
    $worker = new Process([PHP_BINARY, __FILE__, 'worker', $mode, $path, $connection]);
    $worker->setTimeout(120)->start();
    $workers[] = $worker;
    return $worker;
};
$run = static function (Process $worker): void {
    if ($worker->wait() !== 0) throw new RuntimeException('N06 worker failed. '.$worker->getErrorOutput());
};
$kill = static function (Process $worker): void {
    $worker->signal(9);
    try { $worker->wait(); } catch (ProcessSignaledException) {}
    if ($worker->isRunning()) throw new RuntimeException('N06 worker still active.');
};
$service = app(StaffNotifications::class);
$staff = User::factory()->create(['email' => 'n04-smtp-smoke@example.test']);
$staff->assignRole(Role::findOrCreate('viewer', 'web'));
foreach (['viewAny orders', 'view orders', 'update orders'] as $name) {
    $staff->givePermissionTo(Permission::findOrCreate($name, 'web'));
}
$register = static function () use ($service, $staff, &$orders, &$events): StaffNotificationEvent {
    $since = \App\Models\StaffNotificationPreference::query()->where('user_id', $staff->id)->max('enabled_since');
    if ($since !== null) {
        $deadline = microtime(true) + 2;
        while (! (bool) DB::scalar('SELECT UTC_TIMESTAMP(6) > ?', [$since])) {
            if (microtime(true) >= $deadline) throw new RuntimeException('N06 DB clock.');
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
$delivery = static fn (StaffNotificationEvent $event) => StaffNotificationDelivery::query()
    ->where('notification_id', $staff->notifications()->where('staff_event_id', $event->id)->sole()->id)
    ->where('channel', 'mail')->sole();
$pending = static function () use ($register, $service, $delivery): StaffNotificationDelivery {
    $event = $register();
    $service->recover();
    return $delivery($event);
};
$countJobs = static fn (): int => DB::table('jobs')->where('queue', 'n06-recovery')->count();
$ageLock = static function (int $id): void {
    // Только имитация истечения TTL уже завершившегося процесса, не
    // освобождение живой блокировки и не производственная команда.
    DB::table('cache_locks')->where('key', config('cache.prefix').UniqueLock::getKey(new DeliverStaffNotification($id)))
        ->update(['expiration' => time() - 1]);
};
$ageCrash = static function (StaffNotificationDelivery $row) use ($ageLock): void {
    $row->update(['lease_until' => now()->subSecond()]);
    DB::table('jobs')->where('queue', 'n06-recovery')->whereNotNull('reserved_at')
        ->update(['reserved_at' => time() - 91]);
    $ageLock($row->id);
};
$capture = (string) getenv('STAFF_MAIL_SMOKE_CAPTURE');
$smtp = (string) getenv('STAFF_SUBSCRIPTION_SMTP_BARRIER');
$modeFile = (string) getenv('STAFF_N06_SMTP_MODE');
$backlogLog = (string) getenv('STAFF_N06_BACKLOG_LOG');
$captured = static fn (): array => array_map(static fn ($row) => json_decode($row, true, 512, JSON_THROW_ON_ERROR),
    file($capture, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$mode = static fn (string $value) => file_put_contents($modeFile, $value);
$armSmtp = static function () use ($smtp): void {
    foreach (['.ready', '.release', '.drop'] as $suffix) if (is_file($smtp.$suffix)) unlink($smtp.$suffix);
    touch($smtp.'.armed');
};
$releaseSmtp = static function () use ($smtp): void {
    touch($smtp.'.release');
    if (is_file($smtp.'.armed')) unlink($smtp.'.armed');
};
try {
    $check($capture !== '' && is_file($capture) && $smtp !== '' && $modeFile !== '' && $backlogLog !== '', 'изолированный SMTP/queue профиль');
    file_put_contents($capture, '');
    $mode('accept');

    $event = $register();
    ProcessStaffNotificationEvent::dispatch($event->id)->onQueue('n06-recovery');
    $check(! $event->fresh()->processed_at && $countJobs() === 1 && $staff->notifications()->count() === 0, 'T01: заказ сохранён при остановленных воркерах');
    $run($spawn());
    $sent = $delivery($event);
    $check($sent->fresh()->sent_at !== null && $countJobs() === 0 && count($captured()) === 1, 'T03: штатный worker завершил обе стадии');

    // Реальный отказ подключения к broker: отдельный свободный loopback port,
    // Redis сервиса CI не останавливаем и не очищаем.
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (! $socket) throw new RuntimeException('N06 loopback port.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    config([
        'database.redis.n06-unavailable' => ['host' => '127.0.0.1', 'port' => $port, 'database' => 0, 'timeout' => 0.1, 'read_write_timeout' => 0.1],
        'queue.connections.n06-unavailable' => ['driver' => 'redis', 'connection' => 'n06-unavailable', 'queue' => 'n06-recovery', 'retry_after' => 90, 'block_for' => null],
        'queue.default' => 'n06-unavailable',
    ]);
    $event = $register();
    $service->recover();
    $outage = $delivery($event);
    $check($event->fresh()->processed_at !== null && ! $outage->fresh()->sent_at && $outage->fresh()->attempts === 0
        && $outage->fresh()->reason_code === 'queue_dispatch_failed', 'T02: настоящий отказ broker, запись и попытки сохранены');
    config(['queue.default' => 'redis']);
    $service->recover();
    if (app('queue')->connection('redis')->size('n06-recovery') === 0) {
        $ageLock($outage->id);
        $service->recover();
        echo "N06: истечение TTL уникального задания после отказа broker моделировано на тестовом lock\n";
    }
    $check(app('queue')->connection('redis')->size('n06-recovery') === 1, 'T03: восстановленный Redis принял задание');
    $run($spawn('drain', '', 'redis'));
    $check($outage->fresh()->sent_at !== null && count($captured()) === 2, 'T03: реальный Redis worker завершил доставку');
    config(['queue.default' => 'database']);

    $event = $register();
    $pathA = $barrier(); $pathB = $barrier();
    $recoverA = $spawn('recover', $pathA); $recoverB = $spawn('recover', $pathB);
    n06Wait($pathA.'.ready', $recoverA); n06Wait($pathB.'.ready', $recoverB);
    touch($pathA.'.release'); touch($pathB.'.release');
    $run($recoverA); $run($recoverB);
    $concurrent = $delivery($event);
    $check($staff->notifications()->where('staff_event_id', $event->id)->count() === 1 && $countJobs() === 1, 'T05: два независимых recover, одно уведомление/задание');
    $run($spawn());
    $service->recover(); $run($spawn());
    $check($concurrent->fresh()->sent_at !== null && count($captured()) === 3 && $countJobs() === 0, 'T04: повтор recovery без дубля');

    $preSend = $pending();
    $path = $barrier(); $interrupted = $spawn('claim', $path);
    n06Wait($path.'.ready', $interrupted);
    $oldToken = $preSend->fresh()->lease_token;
    $check($oldToken !== null && ! $preSend->fresh()->attempt_started_at, 'T08: lease зафиксирован до begin');
    $kill($interrupted);
    $ageCrash($preSend);
    $service->recover();
    $path = $barrier(); $resumed = $spawn('claim', $path);
    n06Wait($path.'.ready', $resumed);
    try {
        $check($preSend->fresh()->lease_token !== null && $preSend->fresh()->lease_token !== $oldToken, 'T08: новый worker получил новый lease');
        $check($service->beginDelivery($preSend->id, $oldToken) === null && ! $service->finishDelivery($preSend->id, $oldToken, null), 'T10: просроченный token не может завершить новый lease');
    } finally { touch($path.'.release'); }
    $run($resumed);
    $check($preSend->fresh()->sent_at !== null && $preSend->fresh()->attempts === 1 && count($captured()) === 4, 'T08: прерванная до отправки операция восстановлена один раз');

    // SIGTERM на реально начатом SMTP: worker завершает текущую операцию.
    $graceful = $pending();
    $armSmtp(); $worker = $spawn();
    n06Wait($smtp.'.ready', $worker);
    $worker->signal(15);
    $releaseSmtp(); $run($worker);
    $check($graceful->fresh()->sent_at !== null && count($captured()) === 5, 'T35: graceful SIGTERM завершает начатую доставку');

    // SIGKILL после DATA, потерянный ACK и истекший lease: карантин даже
    // без доступного broker. Никакого повторения сомнительного письма.
    $unknown = $pending();
    $armSmtp(); $worker = $spawn();
    n06Wait($smtp.'.ready', $worker);
    $check($unknown->fresh()->attempt_started_at !== null && count($captured()) === 6, 'T09: DATA принят, lease зафиксирован');
    $kill($worker); $releaseSmtp(); $ageCrash($unknown);
    config(['queue.default' => 'n06-unavailable']);
    $service->recover();
    $check($unknown->fresh()->uncertain_at !== null && $unknown->fresh()->failed_at !== null
        && $unknown->fresh()->reason_code === 'lease_expired_after_start', 'T09: карантин без broker');
    config(['queue.default' => 'database']);
    $run($spawn()); $service->recover(); $run($spawn());
    $check(! $service->reopenDelivery($unknown->id) && count($captured()) === 6, 'T17/T20: unknown не повторён автоматически, reopen без сверки запрещён');

    // Операторская сверка достоверна здесь: worker остановлен до первого
    // обращения к почтовому шаблону и sink не получил DATA.
    $confirmed = $pending();
    $path = $barrier(); $worker = $spawn('started', $path);
    n06Wait($path.'.ready', $worker);
    $check($confirmed->fresh()->attempt_started_at !== null && count($captured()) === 6, 'T18: авария после begin, но до SMTP');
    $kill($worker); $ageCrash($confirmed); $service->recover(); $run($spawn());
    $check($confirmed->fresh()->uncertain_at !== null && ! $service->reopenDelivery($confirmed->id), 'T18: без подтверждения reopen запрещён');
    $check($service->reopenDelivery($confirmed->id, true), 'T18: подтверждённое непринятие допускает reopen');
    $service->recover(); $run($spawn());
    $check($confirmed->fresh()->sent_at !== null && count($captured()) === 7, 'T18: та же запись доставлена после сверки');

    $mode('reject451');
    $retry = $pending();
    $notificationId = $retry->notification_id;
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $run($spawn());
        $row = $retry->fresh();
        $delay = abs(Carbon::parse($row->available_at)->timestamp - Carbon::parse($row->updated_at)->timestamp);
        $check($row->attempts === $attempt && ! $row->sent_at && ! $row->uncertain_at
            && abs($delay - (2 ** $attempt) * 60) <= 1, 'T11/T13: SMTP 451, попытка '.$attempt.' и backoff '.(2 ** $attempt).' минут');
        if ($attempt < 5) {
            $service->recover();
            $check($countJobs() === 0, 'T13: преждевременного повтора нет');
            // Имитируем только наступление due time, не меняем счётчик.
            $retry->fresh()->update(['available_at' => now()->subSecond()]);
            $service->recover();
        }
    }
    $check($retry->fresh()->failed_at !== null && $retry->fresh()->attempts === 5, 'T14: пять попыток, терминальный отказ');
    $service->recover(); $run($spawn());
    $attempts = array_slice($captured(), 7);
    $check(count($attempts) === 5 && count(array_unique(array_column($attempts, 'message_id_fingerprint'))) === 1
        && count(array_filter($attempts, fn ($row) => $row['smtp_status'] === 451 && ! $row['accepted'])) === 5,
        'T11/T14: пять реальных отказов с одним Message-ID');
    $mode('accept');
    $check($service->reopenDelivery($retry->id), 'T12/T18: восстановленный SMTP и контролируемый reopen');
    $service->recover(); $run($spawn());
    $attempts = $captured();
    $check($retry->fresh()->sent_at !== null && $retry->fresh()->notification_id === $notificationId
        && count($attempts) === 13 && $attempts[12]['message_id_fingerprint'] === $attempts[7]['message_id_fingerprint'],
        'T12: принятие после восстановления с прежним идентификатором');

    $permanent = $pending(); $run($spawn('permanent'));
    $check($permanent->fresh()->failed_at !== null && $permanent->fresh()->reason_code === 'transport_permanent'
        && ! $permanent->fresh()->uncertain_at && count($captured()) === 13, 'T15: постоянная конфигурационная ошибка без SMTP');
    $staff->revokePermissionTo('view orders');
    $check(! $service->reopenDelivery($permanent->id), 'T18: reopen отозванного адресата отклонён');
    $staff->givePermissionTo('view orders');
    $check($service->reopenDelivery($permanent->id), 'T15: исправление конфигурации и reopen');
    $service->recover(); $run($spawn());
    $check($permanent->fresh()->sent_at !== null && count($captured()) === 14, 'T15: исправленная конфигурация работает');

    $mode('drop');
    $lost = $pending(); $run($spawn()); $mode('accept');
    $check($lost->fresh()->uncertain_at !== null && $lost->fresh()->reason_code === 'transport_uncertain'
        && count($captured()) === 15, 'T16: реально потерян финальный ACK');
    $service->recover(); $run($spawn());
    $check(count($captured()) === 15, 'T17/T20: сомнительная SMTP не повторяется');

    $revoked = $pending(); $staff->revokePermissionTo('view orders');
    $run($spawn()); $staff->givePermissionTo('view orders');
    $check($revoked->fresh()->skipped_at !== null && ! $service->reopenDelivery($revoked->id), 'T21/T19: отзыв ACL при остановленных воркерах, skipped не reopen');
    $optout = $pending();
    $subscriptions = app(StaffNotificationSubscriptions::class);
    $subscriptions->setChannelEnabled($staff, 'order.created', 'mail', false);
    $subscriptions->setChannelEnabled($staff, 'order.created', 'mail', true);
    $run($spawn());
    $check($optout->fresh()->skipped_at !== null && count($captured()) === 15, 'T22/T23: отключение и повторное включение в ожидании не возвращают старую доставку');
    $epoch = $pending(); $run($spawn('epoch'));
    $check($epoch->fresh()->skipped_at !== null && ! $service->reopenDelivery($epoch->id) && ! $service->reopenDelivery($sent->id), 'T24/T19: новая эпоха, sent/skipped терминальны');

    // SMTP восстановился после первой ошибки до терминального состояния:
    // штатный recover, без операторского reopen.
    $mode('reject451');
    $transient = $pending(); $run($spawn());
    $check($transient->fresh()->attempts === 1 && ! $transient->fresh()->failed_at && ! $transient->fresh()->sent_at,
        'T11: временный отказ оставляет доставку ожидающей');
    $mode('accept');
    $transient->fresh()->update(['available_at' => now()->subSecond()]);
    $service->recover(); $run($spawn());
    $mailRows = $captured();
    $check($transient->fresh()->sent_at !== null && $transient->fresh()->attempts === 2
        && count($mailRows) === 17 && $mailRows[15]['message_id_fingerprint'] === $mailRows[16]['message_id_fingerprint'],
        'T12: восстановленный SMTP автоматически завершает ожидающую доставку, тот же Message-ID');

    // Массив больше максимального пакета (500): 501 обычное событие,
    // poison, отложенное и терминальное. Никаких внешних отправок.
    file_put_contents($backlogLog, '');
    $poison = DB::transaction(fn () => $service->register('n06.fixture', 'poison', ['id' => 0])); $events[] = $poison;
    $future = DB::transaction(fn () => $service->register('n06.fixture', 'future', ['id' => 1])); $events[] = $future;
    $future->update(['available_at' => now()->addHour()]);
    $terminal = DB::transaction(fn () => $service->register('n06.fixture', 'terminal', ['id' => 2])); $events[] = $terminal;
    $terminal->update(['failed_at' => now()]);
    $ids = [];
    for ($n = 1; $n <= 501; $n++) {
        $item = DB::transaction(fn () => $service->register('n06.fixture', 'batch-'.$n, ['id' => $n])); $events[] = $item;
        $ids[] = $item->id;
    }
    $first = $service->recover(500);
    $check($first['events'] === 500 && $poison->fresh()->attempts === 1 && $poison->fresh()->reason_code === 'event_processing_failed', 'T25/T26: пакет ограничен, poison не блокирует остальные');
    $run($spawn());
    $service->recover(500); $run($spawn());
    $service->recover(500); $run($spawn());
    $hashes = file($backlogLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $check(StaffNotificationEvent::query()->whereIn('id', $ids)->whereNotNull('processed_at')->count() === 501
        && count($hashes) === 501 && count(array_unique($hashes)) === 501 && ! $future->fresh()->processed_at && ! $terminal->fresh()->processed_at,
        'T25/T26: весь backlog обработан один раз, future/terminal не захватываются');
    echo "N06_MYSQL_RECOVERY_PASS\n";
} finally {
    foreach ($workers as $worker) $worker->stop();
    foreach ($paths as $path) foreach (['', '.ready', '.release'] as $suffix) if (is_file($path.$suffix)) unlink($path.$suffix);
    if ($smtp !== '') foreach (['.armed', '.ready', '.release', '.drop'] as $suffix) if (is_file($smtp.$suffix)) unlink($smtp.$suffix);
    if ($modeFile !== '' && is_file($modeFile)) unlink($modeFile);
    foreach ($events as $event) $event->delete();
    foreach ($orders as $order) $order->delete();
    $staff->delete();
}
