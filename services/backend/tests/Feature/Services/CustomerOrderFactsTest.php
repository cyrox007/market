<?php

namespace Tests\Feature\Services;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\OrderFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerOrderFactsTest extends TestCase
{
    public function test_package_foreign_keys_use_the_canonical_database_column_types(): void
    {
        $schema = DB::connection()->getSchemaBuilder();
        foreach ([
            ['customer_notification_events', 'owner_id', 'users'],
            ['customer_notification_events', 'order_id', 'orders'],
            ['customer_notification_events', 'support_conversation_id', 'support_conversations'],
            ['customer_notification_deliveries', 'event_id', 'customer_notification_events'],
            ['support_conversations', 'owner_id', 'users'],
            ['support_conversations', 'assigned_to', 'users'],
            ['support_messages', 'conversation_id', 'support_conversations'],
            ['support_messages', 'sender_id', 'users'],
            ['support_training_samples', 'conversation_id', 'support_conversations'],
            ['support_moderation_actions', 'conversation_id', 'support_conversations'],
            ['support_moderation_actions', 'actor_id', 'users'],
        ] as [$table, $column, $related]) {
            $this->assertSame(
                $schema->getColumnType($related, 'id', true),
                $schema->getColumnType($table, $column, true),
                "$table.$column → $related.id",
            );
        }
    }

    public function test_creation_is_idempotent_and_visible_only_to_owner(): void
    {
        Http::preventStrayRequests();
        $order = Order::factory()->create(['contact_email' => 'customer@example.test']);
        $facts = app(OrderFacts::class);
        $event = DB::transaction(fn () => $facts->created($order));
        $same = DB::transaction(fn () => $facts->created($order));
        $this->assertSame($event->id, $same->id);
        $this->assertSame(1, CustomerNotificationEvent::count());
        $this->assertSame(1, CustomerNotificationEvent::visibleTo($order->user_id)->count());
        $other = User::factory()->create();
        $this->assertSame(0, CustomerNotificationEvent::visibleTo($other->id)->count());
        DB::table('orders')->where('id', $order->id)->update(['user_id' => $other->id]);
        $this->assertSame(0, CustomerNotificationEvent::visibleTo($order->user_id)->count());
        $this->assertSame(0, CustomerNotificationEvent::visibleTo($other->id)->count());
    }

    public function test_rollback_removes_fact_and_repeated_or_internal_transition_is_not_new_fact(): void
    {
        Http::preventStrayRequests();
        $order = Order::factory()->create(['contact_email' => 'customer@example.test']);
        $facts = app(OrderFacts::class);
        DB::beginTransaction();
        $facts->created($order);
        DB::rollBack();
        $this->assertSame(0, CustomerNotificationEvent::count());
        DB::transaction(function () use ($facts, $order): void {
            $order->status = 'accepted';
            $this->assertSame('order.preparing', $facts->transition($order, 1, 'manager_processing')->type);
            $order->status = 'assembling';
            $this->assertNull($facts->transition($order, 2, 'accepted'));
            $this->assertNull($facts->transition($order, 3, 'assembling'));
            $order->status = 'manager_processing';
            $this->assertNull($facts->transition($order, 4, 'new'));
            $order->status = 'cancelled';
            $this->assertSame('order.cancelled', $facts->transition($order, 5, 'assembling')->type);
        });
        $this->assertSame(2, CustomerNotificationEvent::count());
    }
}
