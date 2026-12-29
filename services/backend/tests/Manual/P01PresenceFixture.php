<?php

use App\Models\User;
use App\Models\ActivityAuditEvent;
use App\Filament\Resources\ActivityAudit\ActivityAuditResource;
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
if (($argv[1] ?? '') === 'checkout-result') {
    $order=Order::findOrFail((int)$argv[2]);
    $event=\App\Models\StaffNotificationEvent::where('event_key','order.created:'.$order->id)->sole();
    $a=User::where('email','p01-a@example.test')->sole();
    $b=User::where('email','p01-b@example.test')->sole();
    if (!$order->guest_checkout || $order->contact_name !== 'Тестовый покупатель' || $event->payload !== ['order_id'=>$order->id] || !$event->processed_at || $order->items()->count()!==1 || $a->notifications()->where('staff_event_id',$event->id)->count()!==1 || $b->notifications()->where('staff_event_id',$event->id)->count()!==1) {
        throw new RuntimeException('Реальный checkout не создал заказ и по одному N03 уведомлению двум операторам.');
    }
    echo json_encode(['order'=>$order->id,'number'=>$order->number,'journal'=>ActivityAuditResource::getUrl('index',['filters'=>['order'=>['id'=>$order->id]]],panel:'admin_sv')],JSON_THROW_ON_ERROR);
    exit(0);
}
if (($argv[1]??'')==='detach-aggregate-offer') {
    // Только ранее созданное синтетическое ТП и его тестовая корневая карточка.
    $offer=Product::findOrFail((int)$argv[2]);
    if ($offer->name !== 'P01 предложение Анны' || $offer->parentProduct?->name !== 'P01 вариативный') {
        throw new RuntimeException('Unexpected fixture for detach');
    }
    app(\App\Actions\Product\DetachVariantFromParentAction::class)->execute($offer);
    if ($offer->fresh()->parent_product_id !== null) {
        throw new RuntimeException('Detach was not persisted');
    }
    exit(0);
}
if (($argv[1]??'')==='aggregate-state') {
    $offer=Product::findOrFail((int)$argv[2]);
    if (!str_starts_with($offer->name,'P01 предложение')&&!str_starts_with($offer->name,'P257 предложение комплекта')) {
        throw new RuntimeException('Unexpected fixture');
    }
    $components=$offer->sellableBundleComponents()->get()->map(fn($sku)=>['sku'=>(int)$sku->id,'qty'=>(int)$sku->pivot->quantity])->values()->all();
    $attr=\App\Models\Product\Attribute::ensureVariantAttribute();
    $value=DB::table('product_product_attributes')->where('product_id',$offer->id)->where('attribute_id',$attr->id)->value('custom_value');
    $events=ActivityAuditEvent::query()->where('subject_type','product')->where('subject_id',$offer->id)->where('source','admin')
        ->whereIn('event_type',['product.updated','product.aggregate_updated','product.edit_opened'])->orderBy('id')->get()->map(fn($e)=>$e->only(['event_type','actor_id','result','details']))->all();
    echo json_encode(['name'=>$offer->name,'parent_product_id'=>$offer->parent_product_id,'variant'=>$value,'price'=>(float)$offer->price,'bundle_price'=>$offer->bundle_price===null?null:(float)$offer->bundle_price,'components'=>$components,'events'=>$events],JSON_THROW_ON_ERROR);
    exit(0);
}
if (($argv[1] ?? '') === 'state') {
    $product = Product::findOrFail((int) $argv[2]);
    $order = Order::findOrFail((int) $argv[3]);

    $history = fn(string $subject,int $id) => ActivityAuditEvent::query()->where('subject_type',$subject)->where('subject_id',$id)->orderBy('created_at')->get()->map(fn($event)=>$event->only(['event_type','actor_id','actor_type','source','result','details','created_at']))->all();
    $productHistory=$history('product',$product->id);$orderHistory=$history('order',$order->id);
    // Расчёты checkout могут создать storefront order.updated, это не действия операторов.
    $updates=fn(array $events,string $subject)=>array_values(array_filter($events,fn($e)=>$e['event_type']===$subject.'.updated'&&$e['source']==='admin'));
    echo json_encode(['name'=>$product->name,'contact_name'=>$order->contact_name,'product_history'=>$productHistory,'order_history'=>$orderHistory,'product_events'=>$updates($productHistory,'product'),'order_events'=>$updates($orderHistory,'order')],JSON_THROW_ON_ERROR);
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
$variantAttr=\App\Models\Product\Attribute::ensureVariantAttribute();
DB::table('product_product_attributes')->insert(['product_id'=>$offer->id,'attribute_id'=>$variantAttr->id,'attribute_value_id'=>null,'custom_value'=>'P01 исходный вариант','created_at'=>now(),'updated_at'=>now()]);
$kit=Product::factory()->create(['name'=>'P257 комплект','is_variable'=>true,'is_sellable_bundle'=>true]);
$kitGroup=Product::factory()->create(['name'=>'P257 составляющая','is_variable'=>true]);
$kitSku=Product::factory()->create(['name'=>'P257 SKU','parent_product_id'=>$kitGroup->id,'price'=>1500]);
$kitOffer=Product::factory()->create(['name'=>'P257 предложение комплекта','parent_product_id'=>$kit->id]);
$kit->sellableBundleGroups()->attach($kitGroup->id);
app(\App\Services\Product\SellableBundle::class)->saveOfferComposition($kitOffer,[['group_id'=>$kitGroup->id,'product_id'=>$kitSku->id,'quantity'=>1]]);
// Отдельный SKU для реального гостевого checkout (не меняем товар конкурентного редактирования).
$sku = Product::factory()->create(['name'=>'P01 checkout SKU','price'=>1000,'stock'=>5,'backorder'=>false]);
$warehouse = \App\Models\Inventory\Warehouse::create(['address_snapshot'=>['path'=>[['kind'=>'region','externalId'=>'region48']]],'name'=>'P01 warehouse','address'=>'Тестовый склад','latitude'=>52.6,'longitude'=>39.6,'source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true,'pickup_enabled'=>true]);
$warehouse->productStocks()->create(['product_id'=>$sku->id,'quantity'=>5]);
\App\Models\Payment\PaymentMethod::updateOrCreate(['code'=>'cash'],['name'=>'Наличные','gateway'=>'manual','is_active'=>true,'is_enabled'=>true]);
$body=['contact_name'=>'Тестовый покупатель','contact_phone'=>'+79001234567','contact_email'=>'p01-customer@example.test','comment'=>'P01 исходный комментарий','payment_method'=>'cash','delivery_type'=>'pickup','pickup_directory_external_id'=>'p01-house','warehouse_id'=>$warehouse->id,'items'=>[['product_id'=>$sku->id,'quantity'=>1]],'accept_offer'=>true,'accept_personal_data'=>true];
echo json_encode(['product'=>$product->id,'variable'=>$variable->id,'offer'=>$offer->id,'variant_attr'=>$variantAttr->id,'kit'=>$kit->id,'kit_group'=>$kitGroup->id,'kit_sku'=>$kitSku->id,'kit_offer'=>$kitOffer->id,'actor'=>$a->id,'actor_b'=>$b->id,'checkout'=>$body],JSON_THROW_ON_ERROR);
