<?php

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationOperationsAccess;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

if (getenv('ADMIN_SESSION_BROWSER_SMOKE') !== '1' || getenv('STAFF_DIAGNOSTICS_SMOKE') !== '1'
    || getenv('APP_ENV') !== 'local' || getenv('APP_URL') !== 'http://127.0.0.1:19845'
    || getenv('DB_CONNECTION') !== 'sqlite'
    || ! str_ends_with((string) getenv('DB_DATABASE'), '/market-admin-session-smoke.sqlite')) {
    throw new RuntimeException('N06: требуется изолированный браузерный стенд.');
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function (): void {
    config(['database.connections.sqlite.transaction_mode' => 'IMMEDIATE', 'database.connections.sqlite.busy_timeout' => 5000]);
});
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, 'N06 fixture: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

$operation = $argv[1] ?? '';
$operatorEmail = 'n06-diagnostics-smoke@example.test';
$otherEmail = 'n06-no-diagnostics-smoke@example.test';
if ($operation === 'seed') {
    $actor = User::factory()->create(['email' => $operatorEmail, 'name' => 'Сотрудник N06', 'password' => 'browser-smoke-only']);
    $other = User::factory()->create(['email' => $otherEmail, 'name' => 'Сотрудник N06 без доступа', 'password' => 'browser-smoke-only']);
    $role = Role::findOrCreate('viewer', 'web');
    $actor->assignRole($role);
    $other->assignRole($role);
    $actor->givePermissionTo(Permission::findByName(StaffNotificationOperationsAccess::DIAGNOSE, 'web'));
    $recipient = User::factory()->create();
    $result = [];
    foreach ([false, true] as $uncertain) {
        $event = StaffNotificationEvent::create([
            'event_key' => 'order.created:n06diagnostics-'.Str::uuid(), 'type' => 'order.created',
            'payload' => ['order_id' => 999999, 'contact_email' => 'private-n06-canary@example.test', 'token' => 'private-n06-secret'],
            'available_at' => now(), 'processed_at' => now(),
        ]);
        $notification = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $notification, 'type' => 'order.created',
            'notifiable_id' => $recipient->id, 'notifiable_type' => $recipient->getMorphClass(),
            'staff_event_id' => $event->id,
            'data' => json_encode(['title' => 'private-n06-title', 'body' => 'private-n06-body'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $delivery = StaffNotificationDelivery::create([
            'notification_id' => $notification, 'channel' => 'mail', 'attempts' => 1,
            'available_at' => now(), 'sent_at' => $uncertain ? null : now(),
            'failed_at' => $uncertain ? now() : null, 'uncertain_at' => $uncertain ? now() : null,
        ]);
        $result[$uncertain ? 'uncertain' : 'sent'] = ['event' => $event->id, 'delivery' => $delivery->id];
    }
    app(\App\Services\StaffNotifications\StaffNotificationRecoveryStatus::class)->record('partial', [
        'events' => 2, 'deliveries' => 3, 'events_selected' => 2, 'deliveries_selected' => 8,
        'dispatch_initiated' => 4, 'dispatch_errors' => 1, 'skipped' => 1, 'quarantined' => 1,
        'deferred' => 2, 'reason_code' => 'queue_dispatch_failed',
    ]);
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit(0);
}
$actor = User::query()->where('email', $operatorEmail)->sole();
if ($operation === 'grant-quarantine') {
    $actor->givePermissionTo(StaffNotificationOperationsAccess::QUARANTINE);
    exit(0);
}
if ($operation === 'revoke') {
    $actor->revokePermissionTo(StaffNotificationOperationsAccess::DIAGNOSE);
    exit(0);
}
throw new RuntimeException('N06: неизвестная тестовая операция.');
