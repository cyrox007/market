<?php

namespace Tests\Feature\Services;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Order\OrderStatus;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\User;
use App\Services\CustomerNotifications\ConfirmedRefund;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFacts;
use App\Services\CustomerNotifications\OrderMailSender;
use App\Services\Order\ManualOrderPayment;
use App\Services\Order\OperatorOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExtendedCustomerOrderFactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['mail.default' => 'array', 'customer_notifications.mail.extended' => true]);
    }

    private function order(array $attributes = []): Order
    {
        return Order::factory()->create($attributes + ['status' => 'assembling', 'total' => 1000, 'contact_email' => 'customer@example.test', 'cooling_until' => now()->subHour()]);
    }

    private function payment(Order $order, float $paid = 0): object
    {
        $method = PaymentMethod::firstOrCreate(['code' => 'cash'], ['name' => 'Наличные', 'gateway' => 'manual']);
        return $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB', 'amount' => 1000, 'amount_paid' => $paid, 'status' => $paid ? 'paid' : 'pending']);
    }

    private function fact(Order $order, string $type): CustomerNotificationEvent
    {
        return CustomerNotificationEvent::where('order_id', $order->id)->where('type', $type)->sole();
    }

    public function test_raiffeisen_confirmed_payment_and_direct_refund_reuse_bound_bank_client(): void
    {
        $method = PaymentMethod::create(['code' => 'raif-test', 'name' => 'Тестовый банк', 'gateway' => 'raiffeisen_ecom']);
        $order = $this->order(['payment_method' => 'raif-test', 'status' => 'manager_processing']);
        $payment = $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB', 'amount' => 1000, 'amount_paid' => 0, 'status' => 'pending']);
        $client = \Mockery::mock(\App\Services\Payment\RaiffeisenEcomClient::class);
        $client->shouldReceive('verifyPaymentSignature')->twice()->andReturn(true);
        $client->shouldReceive('createRefund')->twice()->with($order->number, \Mockery::type('string'), \Mockery::type('float'))->andReturn(['refundStatus' => 'COMPLETED']);
        $factory = \Mockery::mock(\App\Services\Payment\RaiffeisenEcomClientFactory::class);
        $factory->shouldReceive('createForPayment')->times(4)->andReturn($client);
        $this->app->instance(\App\Services\Payment\RaiffeisenEcomClientFactory::class, $factory);
        $job = new \App\Jobs\ProcessRaiffeisenCallbackJob(['event' => 'PAYMENT', '_signature' => 'synthetic',
            'data' => ['order' => ['id' => $order->number], 'id' => 'synthetic-bank-payment', 'amount' => 1000, 'status' => ['value' => 'CONFIRMED']]]);
        $logger = app(\App\Contracts\Gateway\GatewayLoggerInterface::class);
        $job->handle($logger, $factory); $job->handle($logger, $factory);
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
        $this->assertSame(1, $this->fact($order, 'order.paid')->deliveries()->count());
        $service = app(\App\Services\Payment\RaiffeisenEcomRefundService::class);
        $first = $service->refund($payment->fresh(), 400.0);
        $this->assertSame('completed', $first->status);
        $this->assertStringContainsString('Частичный возврат', $this->fact($order, 'order.refund_confirmed')->body);
        $second = $service->refund($payment->fresh(), 600.0);
        $this->assertSame('completed', $second->status);
        $this->assertStringContainsString('Возврат оплаченной суммы', CustomerNotificationEvent::where('type', 'order.refund_confirmed')->latest('id')->firstOrFail()->body);
        $this->assertSame('refunded', $payment->fresh()->getRawOriginal('status'));
    }

    public function test_direct_confirmed_refund_transaction_rolls_back_fact_if_payment_save_fails(): void
    {
        $method = PaymentMethod::create(['code' => 'raif-test', 'name' => 'Тестовый банк', 'gateway' => 'raiffeisen_ecom']);
        $order = $this->order(['payment_method' => 'raif-test', 'status' => 'manager_processing']);
        $payment = $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB', 'amount' => 1000, 'amount_paid' => 1000, 'status' => 'paid']);
        $client = \Mockery::mock(\App\Services\Payment\RaiffeisenEcomClient::class);
        $client->shouldReceive('createRefund')->once()->andReturn(['refundStatus' => 'COMPLETED']);
        $factory = \Mockery::mock(\App\Services\Payment\RaiffeisenEcomClientFactory::class);
        $factory->shouldReceive('createForPayment')->once()->andReturn($client);
        $this->app->instance(\App\Services\Payment\RaiffeisenEcomClientFactory::class, $factory);
        $fail = true;
        $payment::updating(function ($row) use (&$fail, $payment): void {
            if ($fail && $row->id === $payment->id && $row->isDirty('status')) { throw new \RuntimeException('Тестовый сбой записи'); }
        });
        try {
            app(\App\Services\Payment\RaiffeisenEcomRefundService::class)->refund($payment, 400.0);
            $this->fail('Ожидался сбой записи');
        } catch (\RuntimeException $error) { $this->assertSame('Тестовый сбой записи', $error->getMessage()); }
        finally { $fail = false; }
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
        $refund = PaymentRefund::where('payment_id', $payment->id)->sole();
        $this->assertSame('in_progress', $refund->status);
        $this->assertArrayNotHasKey('customer_notice_confirmed_at', $refund->meta);
        $this->assertDatabaseMissing('customer_notification_events', ['order_id' => $order->id, 'type' => 'order.refund_confirmed']);
        $this->assertDatabaseCount('customer_notification_deliveries', 0);
    }

    public function test_mail_activation_does_not_backfill_or_merge_order_and_marketing_preferences(): void
    {
        config(['customer_notifications.mail.extended' => false]);
        $order = $this->order();
        $facts = app(OrderFacts::class);
        DB::transaction(fn () => $facts->cancellationRequested($order, 1));
        $fact = $this->fact($order, 'order.cancellation_requested');
        $this->assertSame(0, $fact->deliveries()->count());
        config(['customer_notifications.mail.extended' => true]);
        DB::transaction(fn () => $facts->cancellationRequested($order, 1));
        $this->assertSame(0, $fact->deliveries()->count());
        $order->user->update(['email_order_notifications' => false, 'email_promotions' => true]);
        $order->cancellationRequest()->create(['reason' => 'Тестовая заявка', 'status' => 'resolved']);
        DB::transaction(fn () => $facts->cancellationReviewed($order, 1));
        $review = $this->fact($order, 'order.cancellation_reviewed');
        app(Deliveries::class)->process($review->deliveries()->sole()->id, app(OrderMailSender::class));
        $this->assertSame('skipped', $review->deliveries()->sole()->state);
    }

    public function test_payment_is_a_separate_full_fact_and_inbox_is_private(): void
    {
        $order = $this->order(['payment_method' => 'cash']);
        PaymentMethod::create(['code' => 'cash', 'name' => 'Наличные', 'gateway' => 'manual']);
        $service = app(ManualOrderPayment::class);
        $payment = $service->record($order->id, null, true);
        $fact = $this->fact($order, 'order.paid');
        $this->assertSame('assembling', $order->fresh()->status);
        $this->assertEquals(1000, $payment->amount_paid);
        $this->assertSame(1, $fact->deliveries()->count());
        $this->withToken($order->user->createToken('test')->plainTextToken)->getJson('/api/v1/notifications')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'order.paid')->assertJsonPath('data.0.target.web_path', '/orders/'.$order->id);
        $this->withToken(User::factory()->create()->createToken('test')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
        $delivery = $fact->deliveries()->sole();
        app(Deliveries::class)->process($delivery->id, app(OrderMailSender::class));
        $this->assertSame('sent', $delivery->fresh()->state);
    }

    public function test_partial_then_full_payment_and_rollback_never_duplicate_or_backfill(): void
    {
        $order = $this->order();
        $payment = $this->payment($order);
        $facts = app(OrderFacts::class);
        DB::transaction(function () use ($order, $payment, $facts): void {
            $before = $facts->paymentState($order);
            $payment->update(['amount_paid' => 400, 'status' => 'partially_paid']);
            $facts->paymentConfirmed($order, $before);
        });
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.paid']);
        DB::beginTransaction();
        $before = $facts->paymentState($order);
        $payment->update(['amount_paid' => 1000, 'status' => 'paid']);
        $facts->paymentConfirmed($order, $before);
        $this->assertDatabaseHas('customer_notification_events', ['type' => 'order.paid']);
        DB::rollBack();
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.paid']);
        $this->assertDatabaseCount('customer_notification_deliveries', 0);
        DB::transaction(function () use ($order, $payment, $facts, $before): void {
            $payment->refresh()->update(['amount_paid' => 1000, 'status' => 'paid']);
            $facts->paymentConfirmed($order, $before);
            $facts->paymentConfirmed($order, $before);
        });
        $this->assertSame(1, $this->fact($order, 'order.paid')->deliveries()->count());
    }

    public function test_cancellation_request_http_replay_and_decision_are_distinct_facts(): void
    {
        $order = $this->order();
        $path = '/api/v1/order-access/'.$order->id.'/cancellation-request';
        $this->withToken(User::factory()->create()->createToken('test')->plainTextToken)->postJson($path, ['reason' => 'Синтетическое обращение'])->assertForbidden();
        $this->withToken($order->user->createToken('test')->plainTextToken);
        $this->postJson($path, ['reason' => 'Синтетическое обращение'])->assertStatus(202);
        $this->postJson($path, ['reason' => 'Повтор обращения'])->assertStatus(202);
        $requestFact = $this->fact($order, 'order.cancellation_requested');
        $this->assertStringContainsString('пока не отменён', $requestFact->body);
        $this->assertSame('assembling', $order->fresh()->status);
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.cancelled']);
        $manager = User::factory()->create(); $manager->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($manager, 'web');
        $operator = app(OperatorOrder::class);
        $operator->reviewCancellation($order->id, ['status' => 'review']);
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.cancellation_reviewed']);
        $operator->reviewCancellation($order->id, ['status' => 'resolved', 'resolution' => 'Синтетическая закрытая запись']);
        $operator->reviewCancellation($order->id, ['status' => 'resolved', 'resolution' => 'Уточнение']);
        $review = $this->fact($order, 'order.cancellation_reviewed');
        $this->assertStringNotContainsString('Синтетическая закрытая запись', $review->body);
        $this->assertSame('assembling', $order->fresh()->status);
        app(Deliveries::class)->process($requestFact->deliveries()->sole()->id, app(OrderMailSender::class));
        $this->assertSame('skipped', $requestFact->deliveries()->sole()->state);
        app(Deliveries::class)->process($review->deliveries()->sole()->id, app(OrderMailSender::class));
        $this->assertSame('sent', $review->deliveries()->sole()->state);
    }

    public function test_actual_cancellation_records_decision_but_only_cancellation_mail(): void
    {
        config(['customer_notifications.mail.cancelled' => true]);
        $order = $this->order();
        $order->cancellationRequest()->create(['reason' => 'Тестовое обращение', 'status' => 'new']);
        $manager = User::factory()->create(); $manager->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($manager);
        app(OperatorOrder::class)->cancel($order->id, 'Причина отмены', true);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, $this->fact($order, 'order.cancellation_reviewed')->deliveries()->count());
        $this->assertSame(1, $this->fact($order, 'order.cancelled')->deliveries()->count());
    }

    public function test_refunds_are_distinct_confirmed_facts_and_accumulate_only_verified_amounts(): void
    {
        $order = $this->order(['status' => 'cancelled']);
        $payment = $this->payment($order, 1000);
        $make = fn ($key, $amount, $status = 'in_progress') => PaymentRefund::create(['payment_id' => $payment->id, 'refund_id' => $key, 'amount' => $amount, 'status' => $status, 'gateway' => 'manual']);
        $first = $make('synthetic-a', 400);
        $unverified = $make('synthetic-b', 600, 'completed');
        $projection = app(\App\Services\Order\CustomerOrderPresentation::class);
        $before = $projection->present($order->fresh())['payment'];
        $this->assertSame(0.0, $before['amount_refunded']);
        $this->assertSame('paid', $before['status']);
        $this->assertSame('pending', $before['refund_status']);
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.refund_confirmed']);
        $service = app(ConfirmedRefund::class);
        DB::beginTransaction();
        $service->persist($order, $first);
        DB::rollBack();
        $this->assertSame('in_progress', $first->fresh()->status);
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.refund_confirmed']);
        $service->persist($order, $first); $service->persist($order, $first);
        $fact = $this->fact($order, 'order.refund_confirmed');
        $this->assertStringContainsString('Частичный возврат', $fact->body);
        $partial = $projection->present($order->fresh())['payment'];
        $this->assertSame(400.0, $partial['amount_refunded']);
        $this->assertSame('partially_refunded', $partial['status']);
        $this->assertSame('pending', $partial['refund_status']);
        $this->withToken($order->user->createToken('synthetic-presentation')->plainTextToken)
            ->getJson('/api/v1/orders/'.$order->id)->assertOk()
            ->assertJsonPath('order.presentation.payment.amount_refunded', 400)
            ->assertJsonPath('order.presentation.payment.status', 'partially_refunded')
            ->assertJsonPath('order.presentation.payment.refund_status', 'pending');
        $this->assertSame(1, $fact->deliveries()->count());
        $service->persist($order, $unverified);
        $this->assertDatabaseCount('customer_notification_events', 2);
        $this->assertStringContainsString('Возврат оплаченной суммы', CustomerNotificationEvent::latest('id')->firstOrFail()->body);
        $full = $projection->present($order->fresh())['payment'];
        $this->assertSame(1000.0, $full['amount_refunded']);
        $this->assertSame('refunded', $full['status']);
        $this->assertSame('completed', $full['refund_status']);
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_delivery_and_pickup_have_only_existing_real_stages(): void
    {
        foreach (['delivery', 'pickup'] as $mode) {
            $order = $this->order(['delivery_type' => $mode]);
            $order->changeStatus(OrderStatus::SHIPPED);
            $order->changeStatus(OrderStatus::IN_TRANSIT);
            $order->changeStatus(OrderStatus::DELIVERED);
            $this->assertSame($mode === 'delivery' ? 3 : 1, CustomerNotificationEvent::where('order_id', $order->id)->count());
            $this->assertSame($mode === 'delivery' ? 'Заказ доставлен' : 'Заказ получен', $this->fact($order, 'order.delivered')->title);
        }
        $this->assertDatabaseMissing('customer_notification_events', ['type' => 'order.ready_for_pickup']);
    }

    public function test_guest_email_setting_and_expiry_do_not_leak_or_create_account_history(): void
    {
        $order = $this->order(['user_id' => null, 'guest_checkout' => true, 'guest_token_hash' => hash('sha256', str_repeat('a',64))]);
        $this->withHeader('X-Order-Token', str_repeat('a',64))->postJson('/api/v1/order-access/'.$order->id.'/cancellation-request', ['reason' => 'Тестовая заявка'])->assertStatus(202);
        $fact = $this->fact($order, 'order.cancellation_requested');
        $sender = app(OrderMailSender::class);
        $prepared = $sender->prepare($fact, $order);
        $this->assertNotNull($prepared);
        $this->assertStringContainsString('#access=', $prepared->mailable->render());
        $this->assertStringNotContainsString('#access=', $fact->body);
        $sameEmail = User::factory()->create(['email' => $order->contact_email, 'email_order_notifications' => false]);
        $this->assertNull($sender->prepare($fact, $order));
        $sameEmail->update(['email_order_notifications' => true]);
        $this->withToken($sameEmail->createToken('test')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
        $order->created_at = now()->subDays(31); $order->saveQuietly();
        $this->assertStringNotContainsString('#access=', $sender->prepare($fact, $order)->mailable->render());
    }
}
