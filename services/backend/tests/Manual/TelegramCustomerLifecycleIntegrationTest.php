<?php

namespace Tests\Manual;

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\TelegramDialogue;
use App\Models\User;
use App\Services\CustomerNotifications\ConfirmedRefund;
use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\Order\ManualOrderPayment;
use App\Services\Order\OperatorOrder;
use App\Services\Telegram\TelegramOrderChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Run explicitly on a tree combining #312 and #332, with synthetic DB/transport only. */
final class TelegramCustomerLifecycleIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        Queue::fake(); Mail::fake();
        config(['telegram.enabled' => true, 'customer_notifications.telegram_enabled' => true, 'customer_notifications.mail.extended' => true,
            'telegram.bots.test' => ['id' => 999123, 'token' => '999123:synthetic_token_not_real_abcdefghijklmnop', 'secret' => 'synthetic_webhook_secret_never_real_xyz']]);
    }

    private function fixture(): array
    {
        $order = Order::factory()->create(['source' => 'telegram', 'guest_checkout' => true, 'user_id' => null,
            'status' => 'assembling', 'payment_method' => 'cash', 'subtotal' => 1000, 'total' => 1000, 'delivery_cost' => 0,
            'cooling_until' => now()->subHour(), 'contact_email' => 'synthetic@example.test']);
        PaymentMethod::firstOrCreate(['code' => 'cash'], ['name' => 'Synthetic cash', 'gateway' => 'manual']);
        $dialogue = TelegramDialogue::create(['bot_id' => 999123, 'profile' => 'test', 'chat_id' => 456789, 'revision' => 1, 'last_update_id' => 1, 'stage' => 'catalog']);
        $channel = app(TelegramOrderChannel::class);
        DB::transaction(function () use ($order, $dialogue, $channel): void {
            $channel->bind($order, $dialogue);
            self::assertTrue($channel->optIn($dialogue));
        });
        return [$order, $dialogue];
    }

    private function event(Order $order, string $type): CustomerNotificationEvent
    {
        return CustomerNotificationEvent::where('order_id', $order->id)->where('type', $type)->sole();
    }

    private function deliver(CustomerNotificationEvent $event, string $expected = 'sent', bool $mail = true): CustomerNotificationDelivery
    {
        $notice = $event->deliveries()->where('channel', 'telegram')->sole();
        self::assertSame($mail ? 1 : 0, $event->deliveries()->where('channel', 'mail')->count());
        $sender = $this->createMock(CustomerMailSender::class);
        $sender->expects($this->never())->method('prepare');
        $sender->expects($this->never())->method('send');
        app(Deliveries::class)->process($notice->id, $sender);
        app(Deliveries::class)->process($notice->id, $sender);
        self::assertSame($expected, $notice->fresh()->state);
        self::assertSame(1, (int) $notice->fresh()->attempts);
        if ($mail) { self::assertSame('pending', $event->deliveries()->where('channel', 'mail')->sole()->state); }
        return $notice;
    }

    private function newCancellationRequest(Order $order): CustomerNotificationEvent
    {
        // Telegram guest has no web capability token: exercise the same persisted producer
        // as OrderAccessController under the real order lock, not a forged HTTP capability.
        DB::transaction(function () use ($order): void {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $request = $locked->cancellationRequest()->create(['status' => 'new', 'reason' => 'Synthetic']);
            $facts = app(OrderFacts::class);
            $facts->cancellationRequested($locked, $request->id);
            $facts->cancellationRequested($locked, $request->id);
        });
        return $this->event($order, 'order.cancellation_requested');
    }

    private function manager(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($manager, 'web');
    }

    public function test_combined_real_fact_producers_register_once_and_send_without_status_change(): void
    {
        [$order] = $this->fixture();
        $facts = app(OrderFacts::class);
        $before = $facts->paymentState($order);
        $payment = app(ManualOrderPayment::class)->record($order->id, null, true);
        DB::transaction(function () use ($order, $before, $facts): void {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $facts->paymentConfirmed($locked, $before);
            $facts->paymentConfirmed($locked, $before);
        });
        $paid = $this->event($order, 'order.paid');
        self::assertNull($paid->old_status); self::assertNull($paid->new_status);
        $this->deliver($paid);

        $refund = PaymentRefund::create(['payment_id' => $payment->id, 'refund_id' => 'synthetic-pending-refund',
            'amount' => 400, 'status' => 'in_progress', 'gateway' => 'manual']);
        self::assertDatabaseMissing('customer_notification_events', ['order_id' => $order->id, 'type' => 'order.refund_confirmed']);
        $service = app(ConfirmedRefund::class);
        $service->persist($order, $refund); $service->persist($order, $refund);
        $refunded = $this->event($order, 'order.refund_confirmed');
        self::assertNull($refunded->old_status); self::assertNull($refunded->new_status);
        $this->deliver($refunded);

        $requested = $this->newCancellationRequest($order);
        self::assertNull($requested->new_status);
        $this->deliver($requested);
        $this->manager();
        $operator = app(OperatorOrder::class);
        $operator->reviewCancellation($order->id, ['status' => 'review']);
        self::assertDatabaseMissing('customer_notification_events', ['order_id' => $order->id, 'type' => 'order.cancellation_reviewed']);
        $operator->reviewCancellation($order->id, ['status' => 'resolved', 'resolution' => 'Synthetic decision']);
        $operator->reviewCancellation($order->id, ['status' => 'resolved', 'resolution' => 'Synthetic repeat']);
        $reviewed = $this->event($order, 'order.cancellation_reviewed');
        self::assertNull($reviewed->new_status);
        $this->deliver($reviewed);
        self::assertSame('assembling', $order->fresh()->status);
        Http::assertSentCount(4);
        self::assertSame(4, CustomerNotificationEvent::where('order_id', $order->id)->count());
        self::assertSame(4, CustomerNotificationDelivery::where('channel', 'telegram')->count());
        self::assertSame(4, CustomerNotificationDelivery::where('channel', 'mail')->count());
        Mail::assertNothingSent();
    }

    public function test_combined_stale_request_and_old_generation_remain_suppressed(): void
    {
        [$order, $dialogue] = $this->fixture();
        $requested = $this->newCancellationRequest($order);
        $this->manager();
        app(OperatorOrder::class)->reviewCancellation($order->id, ['status' => 'resolved', 'resolution' => 'Synthetic']);
        $this->deliver($requested, 'skipped');
        $reviewed = $this->event($order, 'order.cancellation_reviewed');
        $channel = app(TelegramOrderChannel::class);
        DB::transaction(function () use ($channel, $dialogue): void {
            $channel->optOut($dialogue);
            self::assertTrue($channel->optIn($dialogue));
        });
        $this->deliver($reviewed, 'skipped');
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }
}
