<?php

namespace Tests\Feature\Services;

use App\Events\OrderCreated;
use App\Listeners\Mail\SendOrderCreatedMail;
use App\Models\Mail\MailEvent;
use App\Models\Mail\MailEventLog;
use App\Models\Mail\MailEventTemplate;
use App\Models\Order\Order;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\CustomerNotifications\OrderMailSender;
use App\Services\Mail\MailEventService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CustomerOrderMailCutoverTest extends TestCase
{
    public function test_new_route_preserves_confirmation_and_does_not_log_private_mail_or_replay(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['mail.default' => 'array', 'customer_notifications.mail.created' => true]);
        $order = Order::factory()->create(['contact_email' => 'buyer@example.test']);
        $event = MailEvent::factory()->create(['code' => 'order.created','is_active' => true, 'category' => 'transactional']);
        MailEventTemplate::factory()->create(['mail_event_id' => $event->id, 'is_active' => true, 'is_default' => true,
            'subject' => 'Заказ {{order_number}}', 'body' => 'Заказ {{order_number}} создан']);
        $delivery = DB::transaction(function () use ($order) {
            $facts = app(OrderFacts::class);
            $fact = $facts->created($order);
            $this->assertTrue($facts->manageMail($fact, $order, 'created'));
            return $fact->deliveries()->firstOrFail();
        });
        // Повторная конфигурация не переводит уже зафиксированное письмо назад в legacy.
        config(['customer_notifications.mail.created' => false]);
        $legacy = $this->createMock(MailEventService::class);
        $legacy->expects($this->never())->method('sendMailable');
        (new SendOrderCreatedMail($legacy))->handle(new OrderCreated($order, true));
        app(Deliveries::class)->process($delivery->id, app(OrderMailSender::class));
        $this->assertSame('sent', $delivery->fresh()->state);
        $this->assertSame(0, MailEventLog::count());
        app(Deliveries::class)->process($delivery->id, app(OrderMailSender::class));
        $this->assertSame(1, $delivery->fresh()->attempts);
        // Сериализованное старое событие не теряет прежний маршрут.
        $this->assertFalse((new OrderCreated($order))->customerMailManaged);
    }

    public function test_ordinary_status_opt_out_and_obsolete_status_do_not_send(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['mail.default' => 'array', 'customer_notifications.mail.status' => true]);
        $order = Order::factory()->create(['contact_email' => 'buyer@example.test', 'status' => 'manager_processing']);
        $order->user->update(['email_order_notifications' => false]);
        $row = DB::transaction(function () use ($order) {
            DB::table('orders')->where('id', $order->id)->update(['status' => 'accepted']);
            $order->refresh();
            $facts = app(OrderFacts::class);
            $event = $facts->transition($order, 1, 'manager_processing');
            $this->assertTrue($facts->manageMail($event, $order, 'status'));
            return $event->deliveries()->firstOrFail();
        });
        app(Deliveries::class)->process($row->id, app(OrderMailSender::class));
        $this->assertSame('skipped', $row->fresh()->state);
        $order->user->update(['email_order_notifications' => true]);
        $row2 = DB::transaction(function () use ($order) {
            $facts = app(OrderFacts::class);
            $fact = $facts->transition($order, 2, 'manager_processing');
            $facts->manageMail($fact, $order, 'status');
            return $fact->deliveries()->firstOrFail();
        });
        DB::table('orders')->where('id', $order->id)->update(['status' => 'cancelled']);
        app(Deliveries::class)->process($row2->id, app(OrderMailSender::class));
        $this->assertSame('skipped', $row2->fresh()->state);
    }
}
