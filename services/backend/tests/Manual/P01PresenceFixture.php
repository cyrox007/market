<?php

use App\Models\User;
use App\Models\ActivityAuditEvent;
use App\Filament\Resources\ActivityAudit\ActivityAuditResource;
use App\Services\StaffNotifications\StaffNotifications;
use App\Models\Product\Product;
use App\Models\Order\Order;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('ADMIN_SESSION_BROWSER_SMOKE') !== '1' || ! $app->environment('local')
    || config('app.url') !== 'http://127.0.0.1:19845'
    || DB::connection()->getDriverName() !== 'sqlite'
    || ! str_ends_with(DB::connection()->getDatabaseName(), '/market-admin-session-smoke.sqlite')) {
    throw new RuntimeException('Требуется изолированная локальная база сценария.');
}
if (! config('activity_audit.enabled')) { throw new RuntimeException('P01 browser requires enabled audit.'); }
if (($argv[1] ?? '') === 'expire-b') {
    // Только изолированное окружение, проверенное выше, и созданный тестовый сотрудник.
    $operator = User::where('email','p01-b@example.test')->sole();
    if (DB::table('sessions')->where('user_id',$operator->id)->delete() < 1) {
        throw new RuntimeException('Нет активной тестовой сессии для проверки истечения.');
    }
    exit(0);
}
if (($argv[1] ?? '') === 'cleanup-notification') {
    // Только собственное событие P01: следующий сценарий N02 проверяет пустой журнал.
    $order = Order::findOrFail((int) $argv[2]);
    $event = \App\Models\StaffNotificationEvent::where('event_key','order.created:'.$order->id)->sole();
    if ($order->contact_name !== 'P01 покупатель Анны' || $event->payload !== ['order_id'=>$order->id]) {
        throw new RuntimeException('Очистка разрешена только для синтетического заказа P01 после проверки.');
    }
    $admin = User::where('email','admin-session-smoke@example.test')->sole();
    $adminCount = $admin->notifications()->where('staff_event_id',$event->id)->count();
    if ($adminCount !== 1) {
        throw new RuntimeException('Не подтверждена причина загрязнения следующего сценария N02.');
    }
    $eventId = $event->id;
    $event->delete();
    if (DB::table('notifications')->where('staff_event_id',$eventId)->exists()) {
        throw new RuntimeException('Остались уведомления удалённого синтетического события.');
    }
    $remaining = $admin->notifications()->whereNotNull('staff_event_id')->count();
    if ($remaining !== 0) { throw new RuntimeException('Общая фикстура N02 содержит постороннюю историю.'); }
    echo json_encode(['p01_admin_notification_before'=>$adminCount,'p01_notification_after'=>0,'n02_initial_notifications'=>$remaining],JSON_THROW_ON_ERROR);
    exit(0);
}
if (($argv[1] ?? '') === 'state') {
    $product = Product::findOrFail((int) $argv[2]);
    $order = Order::findOrFail((int) $argv[3]);
    $events = fn (string $subject, int $id) => ActivityAuditEvent::query()->where('subject_type', $subject)->where('subject_id', $id)->where('event_type', $subject.'.updated')->orderBy('created_at')->get()->map(fn ($event) => $event->only(['actor_id','actor_type','source','result','details']))->all();
    echo json_encode(['name'=>$product->name,'contact_name'=>$order->contact_name,'product_events'=>$events('product',$product->id),'order_events'=>$events('order',$order->id)], JSON_THROW_ON_ERROR);
    exit(0);
}
$a = User::factory()->create(['name' => 'P01 Анна', 'email' => 'p01-a@example.test', 'password' => 'browser-smoke-only']);
$b = User::factory()->create(['name' => 'P01 Борис', 'email' => 'p01-b@example.test', 'password' => 'browser-smoke-only']);
Permission::findOrCreate('viewAny product_collections', 'web');
$manager = Role::findOrCreate('manager', 'web');
$editor = Role::findOrCreate('editor', 'web');
$manager->syncPermissions([]);
$editor->syncPermissions([]);
$a->assignRole($manager, $editor);
$b->assignRole($manager, $editor);
foreach (['viewAny products', 'view products', 'update products', 'viewAny orders', 'view orders', 'update orders'] as $name) {
    $permission = Permission::findOrCreate($name, 'web');
    $a->givePermissionTo($permission);
    $b->givePermissionTo($permission);
}
if ($a->can('viewAny product_collections') || $b->can('viewAny product_collections')) { throw new RuntimeException('P01 fixture must not grant access to unrelated product collections.'); }
$product = Product::factory()->create(['name' => 'P01 товар']);
$variable = Product::factory()->create(['name'=>'P01 вариативный','is_variable'=>true]);
$offer = Product::factory()->create(['name'=>'P01 предложение','parent_product_id'=>$variable->id]);
$order = Order::factory()->create(['contact_name'=>'P01 покупатель','contact_phone'=>'+79001234567','contact_email'=>'p01-customer@example.test','comment'=>'P01 исходный комментарий']);
$notifications = app(StaffNotifications::class);
$event = $notifications->register('order.created', (string) $order->id, ['order_id'=>$order->id]);
$notifications->processEvent($event->id);
echo json_encode(['product'=>$product->id,'variable'=>$variable->id,'offer'=>$offer->id,'order'=>$order->id,'number'=>$order->number,'actor'=>$a->id,'journal'=>ActivityAuditResource::getUrl('index', ['filters'=>['order'=>['id'=>$order->id]]], panel:'admin_sv')], JSON_THROW_ON_ERROR);
