<?php

namespace Tests\Feature\Shipping;

use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Product;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PilotCheckoutLifecycleTest extends TestCase
{
    protected function scenario(): array
    {
        Queue::fake();
        Http::fake(function ($request) {
            $region = ['kind' => 'region', 'externalId' => 'region48', 'name' => 'Липецкая область'];
            return Http::response(['target' => str_ends_with($request->url(), '/region48') ? $region : ['kind' => 'building', 'externalId' => 'house', 'name' => '1'],
                'path' => [$region, ['kind' => 'locality', 'externalId' => 'lipetsk', 'name' => 'Липецк']], 'label' => 'Липецк, тестовый дом 1']);
        });
        $sku = Product::factory()->create(['price' => 1500, 'stock' => 5, 'backorder' => false]);
        $w = Warehouse::create(['name' => 'Central', 'is_active' => true]);
        $w->productStocks()->create(['product_id' => $sku->id, 'quantity' => 5]);
        $w->deliveryProfiles()->create(['name' => 'Область', 'coverage_type' => 'locations',
            'directory_territories' => [['region_id' => 'region48']], 'base_price' => 500, 'service_tariffs' => []]);
        PaymentMethod::create(['name' => 'Наличные', 'code' => 'cash', 'gateway' => 'manual', 'is_active' => true, 'is_enabled' => true]);
        return [$sku, $w, ['directory_external_id' => 'house', 'delivery_type' => 'delivery', 'warehouse_id' => $w->id,
            'payment_method' => 'cash', 'contact_name' => 'Покупатель', 'contact_phone' => '+79001234567',
            'contact_email' => 'pilot@example.test', 'accept_offer' => true, 'accept_personal_data' => true,
            'items' => [['product_id' => $sku->id, 'quantity' => 1]]]];
    }

    public function test_repeat_checkout_is_one_order_and_cancel_releases_order_reservation(): void
    {
        [$sku, $w, $body] = $this->scenario();
        $this->postJson('/api/v1/cart', ['product_id' => $sku->id, 'quantity' => 1])->assertCreated();
        $this->assertDatabaseCount('cart_stock_reservations', 1);
        $key = 'checkout-test-key-0001';
        $first = $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/orders', $body)->assertCreated();
        $this->postJson('/api/v1/orders', $body)->assertCreated()->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('order.id', $first->json('order.id'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('cart_stock_reservations', 0);
        $this->assertEquals(1, $w->productStocks()->first()->reserved_quantity);
        $this->postJson('/api/v1/orders', array_replace($body, ['contact_name' => 'Другой']))->assertConflict();
        $this->withHeader('X-Order-Token', $first->json('guest_order_token'))
            ->postJson('/api/v1/order-access/'.$first->json('order.id').'/cancel')->assertOk();
        $this->assertEquals(0, $w->productStocks()->first()->reserved_quantity);
        $this->assertEquals(5, $w->productStocks()->first()->quantity);
    }

    public function test_checkout_registers_one_staff_event_and_replay_does_not_queue_another(): void
    {
        [, , $body] = $this->scenario();
        config([
            'queue.default' => 'database',
            'staff_notifications.mail_enabled' => true,
            'staff_notifications.mail_activation_id' => '123e4567-e89b-42d3-a456-426614174000',
        ]);
        $recipient = \App\Models\User::factory()->create(['email_order_notifications' => false])
            ->assignRole(\Spatie\Permission\Models\Role::findOrCreate('editor', 'web'));
        foreach (['view orders', 'update orders'] as $permission) {
            $recipient->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web'));
        }
        $this->mock(\App\Services\Mail\MailEventService::class)
            ->shouldReceive('sendStaffNotification')->never();
        $key = 'staff-event-checkout-0001';
        $first = $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/orders', $body)->assertCreated();
        $id = $first->json('order.id');
        $event = \App\Models\StaffNotificationEvent::query()->sole();
        $this->assertSame('order.created:'.$id, $event->event_key);
        $this->assertSame(['order_id' => $id], $event->payload);
        $this->assertSame('123e4567-e89b-42d3-a456-426614174000', $event->mail_activation_id);
        $this->assertNull($event->processed_at);
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
        Queue::assertPushed(\App\Jobs\ProcessStaffNotificationEvent::class, 1);
        $this->postJson('/api/v1/orders', $body)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('staff_notification_events', 1);
        Queue::assertPushed(\App\Jobs\ProcessStaffNotificationEvent::class, 1);
        $service = app(\App\Services\StaffNotifications\StaffNotifications::class);
        (new \App\Jobs\ProcessStaffNotificationEvent($event->id))->handle($service);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertDatabaseCount('notifications', 1);
        $delivery = \App\Models\StaffNotificationDelivery::sole();
        $this->assertSame($recipient->notifications()->sole()->id, $delivery->notification_id);
        $this->assertSame('mail', $delivery->channel);
        $this->assertNull($delivery->sent_at);
        Queue::assertPushed(\App\Jobs\DeliverStaffNotification::class,
            fn ($job) => $job->deliveryId === $delivery->id);
        Queue::assertPushed(\App\Jobs\DeliverStaffNotification::class, 1);
        $this->assertDatabaseCount('staff_notification_deliveries', 1);
        $this->assertDatabaseCount('orders', 1);
        $this->withHeader('X-Order-Token', $first->json('guest_order_token'))
            ->postJson('/api/v1/order-access/'.$id.'/cancel')->assertOk();
        $this->assertDatabaseCount('staff_notification_events', 2);
        $this->assertDatabaseHas('staff_notification_events', ['type' => 'order.created']);
        $cancelled = \App\Models\StaffNotificationEvent::where('type', 'order.cancelled')->sole();
        $this->assertSame(['order_id' => (int) $id], $cancelled->payload);
    }

    public function test_default_disabled_staff_email_preserves_checkout_and_notification_center(): void
    {
        [, , $body] = $this->scenario();
        // В тестовом окружении нет явной эксплуатационной активации.
        $this->assertFalse(config('staff_notifications.mail_enabled'));
        $this->assertNull(config('staff_notifications.mail_activation_id'));
        config(['queue.default' => 'database']);
        $recipient = \App\Models\User::factory()->create()
            ->assignRole(\Spatie\Permission\Models\Role::findOrCreate('editor', 'web'));
        foreach (['view orders', 'update orders'] as $permission) {
            $recipient->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web'));
        }
        $this->mock(\App\Services\Mail\MailEventService::class)
            ->shouldReceive('sendStaffNotification')->never();
        $first = $this->postJson('/api/v1/orders', $body)->assertCreated();
        $event = \App\Models\StaffNotificationEvent::query()->sole();
        $this->assertSame('order.created:'.$first->json('order.id'), $event->event_key);
        $this->assertNull($event->mail_activation_id);
        Queue::assertPushed(\App\Jobs\ProcessStaffNotificationEvent::class, 1);
        (new \App\Jobs\ProcessStaffNotificationEvent($event->id))
            ->handle(app(\App\Services\StaffNotifications\StaffNotifications::class));
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(1, app(\App\Services\StaffNotifications\StaffNotificationInbox::class)->unreadCountFor($recipient));
        $this->assertTrue($recipient->notifications()->sole()->data['staff_inbox_visible']);
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
        Queue::assertNotPushed(\App\Jobs\DeliverStaffNotification::class);
        // Обычное покупательское письмо по-прежнему поставлено в очередь.
        Queue::assertPushed(\Illuminate\Events\CallQueuedListener::class,
            fn ($job) => $job->class === \App\Listeners\Mail\SendOrderCreatedMail::class);
    }


    public function test_checkout_keeps_order_and_safe_staff_event_reason_when_queue_push_fails(): void
    {
        [, , $body] = $this->scenario();
        // Реальный database queue push только служебного задания в
        // отсутствующую таблицу изолированной тестовой БД; buyer jobs fake.
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'n06_unavailable_jobs']);
        Queue::fake()->except([\App\Jobs\ProcessStaffNotificationEvent::class]);
        $recipient = \App\Models\User::factory()->create()
            ->assignRole(\Spatie\Permission\Models\Role::findOrCreate('editor', 'web'));
        foreach (['view orders', 'update orders'] as $permission) {
            $recipient->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web'));
        }
        $first = $this->withHeader('Idempotency-Key', 'n06-queue-unavailable-checkout')->postJson('/api/v1/orders', $body)->assertCreated();
        $event = \App\Models\StaffNotificationEvent::query()->sole();
        $this->assertSame('order.created:'.$first->json('order.id'), $event->event_key);
        $this->assertSame('queue_dispatch_failed', $event->reason_code);
        $this->assertNotNull($event->reason_at);
        $this->assertNull($event->processed_at);
        $this->assertSame(0, (int) $event->attempts);
        $this->assertDatabaseCount('orders', 1);
        Queue::assertPushed(\Illuminate\Events\CallQueuedListener::class,
            fn ($job) => $job->class === \App\Listeners\Mail\SendOrderCreatedMail::class);
        $this->postJson('/api/v1/orders', $body)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertSame($event->id, \App\Models\StaffNotificationEvent::query()->sole()->id);
        app(\App\Services\StaffNotifications\StaffNotifications::class)->processEvent($event->id);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame(1, $recipient->notifications()->count());
    }

    public function test_checkout_outer_rollback_does_not_dispatch_staff_event_or_mail(): void
    {
        [, , $body] = $this->scenario();
        $depth = \Illuminate\Support\Facades\DB::transactionLevel();
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $this->postJson('/api/v1/orders', $body)->assertCreated();
            $this->assertDatabaseCount('orders', 1);
            $this->assertDatabaseCount('staff_notification_events', 1);
            Queue::assertNotPushed(\App\Jobs\ProcessStaffNotificationEvent::class);
        } finally {
            \Illuminate\Support\Facades\DB::rollBack($depth);
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('staff_notification_events', 0);
        $this->assertDatabaseCount('staff_notification_deliveries', 0);
        Queue::assertNotPushed(\App\Jobs\ProcessStaffNotificationEvent::class);
        Queue::assertNotPushed(\App\Jobs\DeliverStaffNotification::class);
    }

    public function test_private_price_is_locked_in_order_and_expiry_requires_new_price_confirmation(): void
    {
        [$sku, $w, $body] = $this->scenario();
        $link = PrivatePriceLink::create(['name' => 'Avito', 'product_id' => $sku->id, 'price' => 1000, 'expires_at' => now()->addMinute()]);
        $this->postJson('/api/v1/private-offers/activate', ['token' => $link->rotateToken()])->assertOk()->assertCookie('has_private_offer', '1', false);
        $this->withHeader('X-Private-Price-Context', (string) $link->id);
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1000])->assertCreated()->assertJsonPath('order.subtotal', 1000);
        $this->travel(1)->minutes();
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1000])->assertConflict();
        $this->postJson('/api/v1/orders', $body)->assertConflict();
        $this->postJson('/api/v1/orders', $body + ['expected_subtotal' => 1500])->assertCreated()->assertJsonPath('order.subtotal', 1500);
        $this->assertEquals(1000, Order::first()->subtotal);
    }
    public function test_checkout_assigns_its_first_saved_address_as_default(): void
    {
        [$sku, $warehouse, $body] = $this->scenario();
        $user = \App\Models\User::factory()->create();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', $body)->assertCreated();
        $this->assertSame(1, $user->addresses()->count());
        $this->assertSame(1, $user->addresses()->where('is_default', true)->count());
    }

    public function test_checkout_preserves_an_existing_primary_address(): void
    {
        [$sku, $warehouse, $body] = $this->scenario();
        $user = \App\Models\User::factory()->create();
        $primary = \App\Models\Address\Address::factory()->create([
            'user_id' => $user->id, 'is_default' => true,
        ]);
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/orders', $body)->assertCreated();
        $this->assertSame(2, $user->addresses()->count());
        $this->assertSame(1, $user->addresses()->where('is_default', true)->count());
        $this->assertSame($primary->id, $user->addresses()->where('is_default', true)->value('id'));
    }

}
