<?php

use App\Models\Order\Order;
use App\Models\StaffNotificationDelivery;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotifications;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

function configureStaffMailSmoke(): void
{
    $sqlite = app()->environment('local') && getenv('ADMIN_SESSION_BROWSER_SMOKE') === '1'
        && DB::connection()->getDriverName() === 'sqlite'
        && str_ends_with(DB::connection()->getDatabaseName(), '/market-admin-session-smoke.sqlite');
    $mysql = app()->environment('testing') && DB::connection()->getDriverName() === 'mysql'
        && DB::connection()->getDatabaseName() === 'activity_audit_ci'
        && config('database.connections.mysql.host') === '127.0.0.1';
    if (getenv('STAFF_MAIL_SMOKE') !== '1' || (! $sqlite && ! $mysql)) {
        throw new RuntimeException('N04: требуется изолированный тестовый стенд.');
    }
    config([
        'app.url' => 'http://127.0.0.1:19845',
        'staff_notifications.mailer' => 'smtp',
        'staff_notifications.mail_enabled' => true,
        'staff_notifications.mail_activation_id' => '123e4567-e89b-42d3-a456-426614174000',
        'mail.mailers.smtp' => [
            'transport' => 'smtp', 'scheme' => 'smtp', 'host' => '127.0.0.1', 'port' => 19846,
            'username' => null, 'password' => null, 'timeout' => 5, 'local_domain' => 'n04.loopback',
        ],
        'mail.from' => ['address' => 'n04-sender@example.test', 'name' => 'N04 smoke'],
    ]);
}

/** @return array{Order, User, StaffNotificationDelivery, \App\Models\StaffNotificationEvent} */
function createStaffMailSmokeOrder(): array
{
    $staff = User::factory()->create(['email' => 'n04-smtp-smoke@example.test', 'password' => 'browser-smoke-only']);
    $staff->assignRole(Role::findOrCreate('viewer', 'web'));
    foreach (['viewAny orders', 'view orders', 'update orders'] as $name) {
        $staff->givePermissionTo(Permission::findOrCreate($name, 'web'));
    }
    $service = app(StaffNotifications::class);
    [$order, $event] = DB::transaction(static function () use ($service): array {
        $order = Order::factory()->create([
            'contact_name' => 'N04BUYERSECRET', 'contact_email' => 'n04-private-buyer@example.test',
            'contact_phone' => '+79991234567', 'comment' => 'N04COMMENTSECRET',
        ]);
        return [$order, $service->register('order.created', (string) $order->id, ['order_id' => $order->id])];
    });
    $service->processEvent($event->id);
    $notification = $staff->notifications()->where('staff_event_id', $event->id)->sole();
    $delivery = StaffNotificationDelivery::where('notification_id', $notification->id)->where('channel', 'mail')->sole();
    return [$order, $staff, $delivery, $event];
}

function staffMailSmokeOrderState(Order $order): array
{
    return [
        'id' => $order->id, 'number' => (string) $order->number,
        'status' => $order->getRawOriginal('status'), 'updated_at' => $order->getRawOriginal('updated_at'),
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N04 isolated fixture: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});
configureStaffMailSmoke();
if (! app()->environment('local')) {
    throw new RuntimeException('N04 CLI браузера требует SQLite-стенд.');
}
$mode = $argv[1] ?? '';
if ($mode === 'send') {
    [$order, $staff, $delivery] = createStaffMailSmokeOrder();
    $service = app(StaffNotifications::class);
    $service->processDelivery($delivery->id);
    $service->processDelivery($delivery->id);
    $delivery->refresh();
    if (! $delivery->sent_at || $delivery->attempts !== 1 || $delivery->failed_at || $delivery->uncertain_at) {
        throw new RuntimeException('N04: SMTP-доставка должна завершиться один раз.');
    }
    echo json_encode(staffMailSmokeOrderState($order->fresh()), JSON_THROW_ON_ERROR);
    exit(0);
}
$order = Order::query()->findOrFail((int) ($argv[2] ?? 0));
if ($order->contact_name !== 'N04BUYERSECRET') {
    throw new RuntimeException('N04: неверная синтетическая запись.');
}
$staff = User::query()->where('email', 'n04-smtp-smoke@example.test')->sole();
if ($mode === 'revoke') {
    $staff->revokePermissionTo('view orders');
    if (Gate::forUser($staff->fresh())->allows('view', $order) || ! Gate::forUser($staff->fresh())->allows('update', $order)) {
        throw new RuntimeException('N04: требуется точечный отзыв только права просмотра.');
    }
} elseif ($mode === 'restore') {
    $staff->givePermissionTo('view orders');
} elseif ($mode === 'delete') {
    $order->delete();
} elseif ($mode === 'state') {
    echo json_encode(staffMailSmokeOrderState($order), JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('N04: неизвестная тестовая операция.');
}
