<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\Gateway\GatewayLoggerInterface;
use App\Jobs\ProcessSberbankCallbackJob;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Payment\Gateways\SberbankAcquiringGateway;
use App\Payment\Gateways\SberbankPaymentResponse;
use App\Services\Order\AutomaticOrderRefunds;
use App\Services\Payment\SberbankAcquiringClient;
use Illuminate\Http\Request;
use Tests\TestCase;
use Vanilo\Payment\Models\PaymentProxy;
use Vanilo\Payment\Models\PaymentStatusProxy;

class SberbankReconciliationTest extends TestCase
{
    private const BANK_ID = 'a67b0ced-c9a4-4cfb-bce3-b9595afaafc1';

    private function payment(string $orderStatus = 'awaiting_payment', string $paymentStatus = 'pending', float $amountPaid = 0): array
    {
        $method = PaymentMethod::create([
            'code' => 'sber-test', 'name' => 'Сбербанк',
            'gateway' => 'sberbank_acquiring', 'is_active' => true, 'is_enabled' => true,
        ]);
        $order = Order::factory()->create(['status' => $orderStatus, 'total' => 1234.56]);
        if ($orderStatus === 'cancelled') {
            $order->updateQuietly(['cooling_until' => now()->addHour()]);
            $order->statusHistory()->create(['status' => 'cancelled']);
        }
        $payment = $order->payments()->create([
            'payment_method_id' => $method->id, 'currency' => 'RUB',
            'amount' => 1234.56, 'amount_paid' => $amountPaid,
            'status' => $paymentStatus, 'remote_id' => self::BANK_ID,
        ]);
        return [$order, $payment];
    }

    private function simulateSberCallback(Order $order, array $bankData): void
    {
        $mock = \Mockery::mock(SberbankAcquiringClient::class);
        $mock->shouldReceive('getOrderStatusExtended')->once()
            ->with(self::BANK_ID, $order->number)->andReturn($bankData);
        $this->app->instance(SberbankAcquiringClient::class, $mock);
        (new ProcessSberbankCallbackJob([
            'mdOrder' => self::BANK_ID, 'orderNumber' => $order->number,
            'status' => 1, 'operation' => 'deposited',
        ]))->handle(app(GatewayLoggerInterface::class));
    }

    public function test_gateway_response_follows_installed_vanilo_contract(): void
    {
        $response = new SberbankPaymentResponse('payment', true, PaymentStatusProxy::PAID(),
            null, self::BANK_ID, 1234.56);
        $this->assertTrue($response->wasSuccessful());
        $this->assertEquals(1234.56, $response->getAmountPaid());
        $this->assertEquals(1234.56, $response->getTransactionAmount());
        $this->assertNotNull($response->getNativeStatus());

        $unpaid = new SberbankPaymentResponse('payment', false, PaymentStatusProxy::DECLINED(),
            'Rejected', self::BANK_ID, 1234.56);
        $this->assertNull($unpaid->getAmountPaid());
        $this->assertSame(0.0, $unpaid->getTransactionAmount());
    }

    public function test_confirmed_bank_kopecks_are_recorded_as_rubles_exactly_once(): void
    {
        config(['activity_audit.enabled' => true]);
        [$order, $payment] = $this->payment();
        $mock = \Mockery::mock(SberbankAcquiringClient::class);
        $mock->shouldReceive('getOrderStatusExtended')->once()->with(self::BANK_ID,$order->number)->andReturn(['errorCode'=>0,'orderStatus'=>2,'amount'=>123456]);
        $this->app->instance(SberbankAcquiringClient::class,$mock);
        \Illuminate\Support\Facades\Bus::dispatchSync(new ProcessSberbankCallbackJob(['mdOrder'=>self::BANK_ID,'orderNumber'=>$order->number,'status'=>1,'operation'=>'deposited']));
        $this->assertEquals(1234.56, (float) $payment->fresh()->amount_paid);
        $this->assertEquals('paid', (string) $payment->fresh()->getRawOriginal('status'));
        $event = \App\Models\ActivityAuditEvent::where('event_type','payment.updated')->where('subject_id',$order->id)->get()->first(fn($row)=>($row->details['new_payment_status']??null)==='paid');
        $this->assertNotNull($event);
        $this->assertSame('bank',$event->source);
        $this->assertSame('bank',$event->actor_type);
        $this->assertNull($event->actor_id);
        $this->assertSame('pending',$event->details['previous_payment_status']);
        $this->assertEquals([0,1234.56],$event->details['changes']['amount_paid']);
        (new ProcessSberbankCallbackJob(['mdOrder'=>self::BANK_ID,'orderNumber'=>$order->number]))->handle(app(GatewayLoggerInterface::class));
        $this->assertSame(1, \App\Models\CustomerNotificationEvent::where('order_id', $order->id)->where('type', 'order.paid')->count());
    }

    public function test_bank_deposited_date_is_saved_only_from_verified_payment(): void
    {
        [$order, $payment] = $this->payment();
        $this->travel(3)->minutes();
        $deposited = now()->subMinute()->utc()->startOfSecond();
        $this->simulateSberCallback($order, ['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456,
            'orderId' => self::BANK_ID, 'depositedDate' => $deposited->getTimestamp() * 1000]);
        $this->assertEquals($deposited->format('Y-m-d H:i:s'), $payment->fresh()->bank_paid_at);
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
    }

    public function test_payment_return_requires_order_access_and_confirms_status_at_the_bank(): void
    {
        [$order, $payment] = $this->payment();
        $token = str_repeat('a', 64);
        $order->updateQuietly(['guest_token_hash' => hash('sha256', $token)]);
        $path = '/api/v1/order-access/'.$order->id.'/payment-status';
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->once()
            ->with(self::BANK_ID, $order->number)->andReturn(['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456]);
        $this->app->instance(SberbankAcquiringClient::class, $client);

        $this->postJson($path)->assertForbidden();
        $this->withHeader('X-Order-Token', $token)->postJson($path)->assertOk();
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
    }

    public function test_order_number_only_callback_checks_stored_bank_payment_id(): void
    {
        [$order, $payment] = $this->payment();
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->once()
            ->with(self::BANK_ID, $order->number)
            ->andReturn(['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456]);
        $this->app->instance(SberbankAcquiringClient::class, $client);
        (new ProcessSberbankCallbackJob([
            'orderNumber' => $order->number, 'status' => 1, 'operation' => 'deposited',
        ]))->handle(app(GatewayLoggerInterface::class));

        $this->assertEquals(1234.56, (float) $payment->fresh()->amount_paid);
        $this->assertSame('paid', (string) $payment->fresh()->getRawOriginal('status'));
    }

    public function test_callback_without_persisted_bank_payment_id_is_not_confirmed(): void
    {
        [$order, $payment] = $this->payment();
        $payment->remote_id = null;
        $payment->save();
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldNotReceive('getOrderStatusExtended');
        $this->app->instance(SberbankAcquiringClient::class, $client);
        (new ProcessSberbankCallbackJob([
            'mdOrder' => self::BANK_ID, 'orderNumber' => $order->number,
            'status' => 1, 'operation' => 'deposited',
        ]))->handle(app(GatewayLoggerInterface::class));

        $this->assertSame(0.0, (float) $payment->fresh()->amount_paid);
        $this->assertSame('pending', (string) $payment->fresh()->getRawOriginal('status'));
    }

    public function test_failed_bank_status_never_records_an_amount_or_refund_task(): void
    {
        [$order, $payment] = $this->payment();
        $this->simulateSberCallback($order, ['errorCode' => 0, 'orderStatus' => 6, 'amount' => 123456]);
        $this->assertSame(0.0, (float) $payment->fresh()->amount_paid);
        $this->assertDatabaseMissing('order_refund_tasks', ['order_id' => $order->id, 'status' => 'manual_review']);
    }

    public function test_paid_status_with_wrong_amount_is_not_accepted(): void
    {
        [$order, $payment] = $this->payment();
        $this->simulateSberCallback($order, ['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123455]);
        $this->assertSame(0.0, (float) $payment->fresh()->amount_paid);
        $this->assertDatabaseMissing('customer_notification_events', ['order_id' => $order->id, 'type' => 'order.paid']);
    }

    public function test_fractional_bank_status_cannot_confirm_payment(): void
    {
        [$order, $payment] = $this->payment();
        $this->simulateSberCallback($order, ['errorCode' => 0, 'orderStatus' => '2.9', 'amount' => 123456]);
        $this->assertSame(0.0, (float) $payment->fresh()->amount_paid);
    }

    public function test_fractional_bank_amount_cannot_match_the_expected_kopecks(): void
    {
        [$order, $payment] = $this->payment();
        $this->simulateSberCallback($order, ['errorCode' => '0.9', 'orderStatus' => 2, 'amount' => '123456.9']);
        $this->assertSame(0.0, (float) $payment->fresh()->amount_paid);
    }

    public function test_sber_refund_is_opt_in_and_reconciles_without_resending(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        config(['orders.automatic_cancel_refunds' => false, 'orders.sberbank_auto_refunds' => false]);
        $service = app(AutomaticOrderRefunds::class);
        $service->execute($order->id);
        $this->assertDatabaseCount('payment_refunds', 0);

        config(['orders.sberbank_auto_refunds' => true]);
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->twice()->with(self::BANK_ID)
            ->andReturn(['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456,
                    'paymentAmountInfo' => ['refundedAmount' => 0]],
                ['errorCode' => 0, 'orderStatus' => 4, 'amount' => 123456,
                    'paymentAmountInfo' => ['refundedAmount' => 123456]]);
        $client->shouldReceive('refundOrder')->once()
            ->with(\Mockery::type(Order::class), self::BANK_ID, 1234.56, 'CANCEL-SBER-'.$payment->id)
            ->andReturn(['ok' => true]);
        $this->app->instance(SberbankAcquiringClient::class, $client);
        $this->travel(61)->minutes();
        $service->execute($order->id);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id, 'status' => 'in_progress',
            'gateway' => 'sberbank_acquiring', 'amount' => 1234.56,
        ]);
        $service->execute($order->id);
        $service->execute($order->id);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id, 'status' => 'completed',
        ]);
        $this->assertDatabaseCount('payment_refunds', 1);
        $this->assertEquals('refunded', (string) $payment->fresh()->getRawOriginal('status'));
        $this->assertDatabaseHas('order_refund_tasks', [
            'order_id' => $order->id, 'status' => 'completed', 'amount' => 0,
        ]);
    }

    public function test_cancellation_at_or_after_cooling_deadline_stays_in_manual_review(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        $cancelledAt = $order->statusHistory()->where('status', 'cancelled')->firstOrFail()->created_at;
        $order->updateQuietly(['cooling_until' => $cancelledAt]);
        config(['orders.automatic_cancel_refunds' => false, 'orders.sberbank_auto_refunds' => true]);
        $this->app->instance(SberbankAcquiringClient::class, \Mockery::mock(SberbankAcquiringClient::class));

        app(AutomaticOrderRefunds::class)->execute($order->id);

        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertDatabaseHas('order_refund_tasks', [
            'order_id' => $order->id, 'status' => 'manual_review', 'amount' => 1234.56,
        ]);
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
    }

    public function test_operator_can_submit_one_manual_sber_refund_after_cooling(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        $operator = \App\Models\User::factory()->create();
        $service = app(AutomaticOrderRefunds::class);
        $this->assertFalse($service->canManuallyRefundSberbank($order, $payment));
        $this->travel(61)->minutes();
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->twice()->with(self::BANK_ID)->andReturn(
            ['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456, 'paymentAmountInfo' => ['refundedAmount' => 0]],
            ['errorCode' => 0, 'orderStatus' => 4, 'amount' => 123456, 'paymentAmountInfo' => ['refundedAmount' => 123456]],
        );
        $client->shouldReceive('refundOrder')->once()->with(\Mockery::type(Order::class), self::BANK_ID, 1234.56, 'CANCEL-SBER-'.$payment->id)
            ->andReturn(['ok' => true]);
        $this->app->instance(SberbankAcquiringClient::class, $client);

        $refund = $service->manuallyRefundSberbank($order->id, $payment->id, 'Подтверждена отмена', $operator->id);

        $this->assertTrue($refund->isCompleted());
        $this->assertSame($operator->id, (int) $refund->created_by);
        $this->assertSame('Подтверждена отмена', $refund->comment);
        $this->assertFalse($service->canManuallyRefundSberbank($order, $payment->fresh()));
    }

    public function test_sber_refund_timeout_stays_pending_and_never_reissues(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        config(['orders.automatic_cancel_refunds' => true, 'orders.sberbank_auto_refunds' => true]);
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->twice()->with(self::BANK_ID)
            ->andReturn(['errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456,
                'paymentAmountInfo' => ['refundedAmount' => 0]]);
        $client->shouldReceive('refundOrder')->once()
            ->andReturn(['ok' => false, 'error' => 'bank_unconfirmed']);
        $this->app->instance(SberbankAcquiringClient::class, $client);
        $service = app(AutomaticOrderRefunds::class);
        $service->execute($order->id);
        $service->execute($order->id);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id, 'status' => 'in_progress',
        ]);
        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_sber_refund_http_request_converts_rubles_to_kopecks_once(): void
    {
        config([
            'payment.sberbank_acquiring.username' => 'testMerchant',
            'payment.sberbank_acquiring.password' => 'testPassword',
            'payment.sberbank_acquiring.base_url' => 'https://ecomtest.sberbank.ru',
        ]);
        \Illuminate\Support\Facades\Http::fake([
            'https://ecomtest.sberbank.ru/*/refund.do' =>
                \Illuminate\Support\Facades\Http::response(['errorCode' => '0'], 200),
        ]);
        [$order] = $this->payment('cancelled', 'paid', 1234.56);
        $result = app(SberbankAcquiringClient::class)
            ->refundOrder($order, self::BANK_ID, 1234.56, 'CANCEL-SBER-TEST');
        $this->assertTrue($result['ok']);
        \Illuminate\Support\Facades\Http::assertSent(function ($request): bool {
            return str_ends_with($request->url(), '/ecomm/gw/partner/api/v1/refund.do')
                && $request->method() === 'POST'
                && $request['orderId'] === self::BANK_ID
                && $request['amount'] === 123456
                && $request->hasHeader('x-idempotencyKey', 'CANCEL-SBER-TEST');
        });
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_sber_refund_never_calls_bank_without_credentials(): void
    {
        config([
            'payment.sberbank_acquiring.username' => '',
            'payment.sberbank_acquiring.password' => '',
        ]);
        \Illuminate\Support\Facades\Http::fake();
        [$order] = $this->payment('cancelled', 'paid', 1234.56);
        $result = app(SberbankAcquiringClient::class)
            ->refundOrder($order, self::BANK_ID, 1234.56, 'CANCEL-SBER-TEST');
        $this->assertFalse($result['ok']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_partial_bank_refund_does_not_mark_full_refund_completed(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        config(['orders.automatic_cancel_refunds' => true, 'orders.sberbank_auto_refunds' => true]);
        $refundId = 'CANCEL-SBER-' . $payment->id;
        \App\Models\Payment\PaymentRefund::create([
            'payment_id' => $payment->id, 'refund_id' => $refundId,
            'amount' => 1234.56, 'status' => 'in_progress',
            'gateway' => 'sberbank_acquiring',
        ]);

        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->once()->with(self::BANK_ID)
            ->andReturn(['errorCode' => 0, 'orderStatus' => 4, 'amount' => 123456,
                'paymentAmountInfo' => ['refundedAmount' => 25000]]);
        $client->shouldNotReceive('refundOrder');
        $this->app->instance(SberbankAcquiringClient::class, $client);

        app(AutomaticOrderRefunds::class)->execute($order->id);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id, 'status' => 'in_progress',
        ]);
        $this->assertEquals('paid', (string) $payment->fresh()->getRawOriginal('status'));
    }

    public function test_fractional_bank_refund_status_cannot_confirm_completion(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        config(['orders.automatic_cancel_refunds' => true, 'orders.sberbank_auto_refunds' => true]);
        \App\Models\Payment\PaymentRefund::create([
            'payment_id' => $payment->id, 'refund_id' => 'CANCEL-SBER-'.$payment->id,
            'amount' => 1234.56, 'status' => 'in_progress', 'gateway' => 'sberbank_acquiring',
        ]);
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->once()->with(self::BANK_ID)
            ->andReturn(['errorCode' => 0, 'orderStatus' => '4.9', 'amount' => 123456,
                'paymentAmountInfo' => ['refundedAmount' => 123456]]);
        $client->shouldNotReceive('refundOrder');
        $this->app->instance(SberbankAcquiringClient::class, $client);

        app(AutomaticOrderRefunds::class)->execute($order->id);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id, 'status' => 'in_progress',
        ]);
        $this->assertEquals('paid', (string) $payment->fresh()->getRawOriginal('status'));
    }

    public function test_fractional_refunded_amount_cannot_confirm_a_full_bank_refund(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        config(['orders.automatic_cancel_refunds' => true, 'orders.sberbank_auto_refunds' => true]);
        \App\Models\Payment\PaymentRefund::create([
            'payment_id' => $payment->id, 'refund_id' => 'CANCEL-SBER-'.$payment->id,
            'amount' => 1234.56, 'status' => 'in_progress', 'gateway' => 'sberbank_acquiring',
        ]);
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->once()->with(self::BANK_ID)
            ->andReturn(['errorCode' => 0, 'orderStatus' => 4, 'amount' => 123456,
                'paymentAmountInfo' => ['refundedAmount' => '123456.9']]);
        $client->shouldNotReceive('refundOrder');
        $this->app->instance(SberbankAcquiringClient::class, $client);

        app(AutomaticOrderRefunds::class)->execute($order->id);
        $this->assertDatabaseHas('payment_refunds', [
            'payment_id' => $payment->id, 'status' => 'in_progress',
        ]);
        $this->assertEquals('paid', (string) $payment->fresh()->getRawOriginal('status'));
    }

    public function test_late_paid_callback_for_cancelled_order_opens_refund_task_not_sale(): void
    {
        [$order, $payment] = $this->payment('cancelled', 'pending', 0);
        $this->simulateSberCallback($order, [
            'errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456,
        ]);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertEquals(1234.56, (float) $payment->fresh()->amount_paid);
        $this->assertDatabaseHas('order_refund_tasks', [
            'order_id' => $order->id, 'status' => 'manual_review',
            'amount' => 1234.56,
        ]);
        $fact = \App\Models\CustomerNotificationEvent::where('order_id', $order->id)->where('type', 'order.paid')->sole();
        $this->assertStringContainsString('после отмены', $fact->body);
    }

    public function test_refund_completion_rolls_back_all_writes_on_payment_save_failure(): void
    {
        config(['activity_audit.enabled' => true]);
        [$order, $payment] = $this->payment('cancelled', 'paid', 1234.56);
        config(['orders.automatic_cancel_refunds' => true, 'orders.sberbank_auto_refunds' => true]);
        app(\App\Services\Order\OrderRefundTasks::class)->ensure($order);
        $refund = \App\Models\Payment\PaymentRefund::create([
            'payment_id' => $payment->id, 'refund_id' => 'CANCEL-SBER-'.$payment->id,
            'amount' => 1234.56, 'status' => 'in_progress', 'gateway' => 'sberbank_acquiring',
        ]);
        $client = \Mockery::mock(SberbankAcquiringClient::class);
        $client->shouldReceive('getOrderStatusExtended')->twice()->with(self::BANK_ID)
            ->andReturn(['errorCode' => 0, 'orderStatus' => 4, 'amount' => 123456,
                'paymentAmountInfo' => ['refundedAmount' => 123456]]);
        $client->shouldNotReceive('refundOrder');
        $this->app->instance(SberbankAcquiringClient::class, $client);
        $fail = true;
        $payment::updating(function ($row) use (&$fail, $payment): void {
            if ($fail && $row->id === $payment->id && $row->isDirty('status')) {
                throw new \RuntimeException('Simulated payment write failure');
            }
        });
        try {
            app(AutomaticOrderRefunds::class)->execute($order->id);
            $this->fail('Expected the payment update to fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated payment write failure', $e->getMessage());
        } finally {
            $fail = false;
        }
        $this->assertSame('in_progress', $refund->fresh()->status);
        $this->assertSame('paid', (string) $payment->fresh()->getRawOriginal('status'));
        $this->assertDatabaseHas('order_refund_tasks', ['order_id' => $order->id, 'status' => 'manual_review']);
        $this->assertDatabaseMissing('activity_audit_events',['event_type'=>'refund.updated','subject_id'=>$order->id]);
        $this->assertDatabaseMissing('customer_notification_events', ['order_id' => $order->id, 'type' => 'order.refund_confirmed']);
        app(AutomaticOrderRefunds::class)->execute($order->id);
        $this->assertSame('completed', $refund->fresh()->status);
        $this->assertSame('refunded', (string) $payment->fresh()->getRawOriginal('status'));
        $this->assertDatabaseHas('order_refund_tasks', ['order_id' => $order->id, 'status' => 'completed', 'amount' => 0]);
        $event = \App\Models\ActivityAuditEvent::where('event_type','refund.updated')->where('subject_id',$order->id)->sole();
        $this->assertSame('in_progress',$event->details['previous_refund_status']);
        $this->assertSame('completed',$event->details['new_refund_status']);
        $this->assertSame(1, \App\Models\CustomerNotificationEvent::where('order_id', $order->id)->where('type', 'order.refund_confirmed')->count());
        $this->assertSame('system',$event->source);
        $this->assertNull($event->actor_id);
    }

    public function test_registration_status_and_refund_use_ecom_json(): void
    {
        config(['payment.sberbank_acquiring.username' => 'testMerchant',
            'payment.sberbank_acquiring.password' => 'testPassword',
            'payment.sberbank_acquiring.base_url' => 'https://bank.test',
            'payment.sberbank_acquiring.status_path' => null]);
        \Illuminate\Support\Facades\Http::fake([
            'https://bank.test/ecomm/gw/partner/api/v1/register.do' => \Illuminate\Support\Facades\Http::response([
                'errorCode' => '0', 'orderId' => self::BANK_ID, 'formUrl' => 'https://bank.test/pay']),
            'https://bank.test/ecomm/gw/partner/api/v1/getOrderStatusExtended.do' => \Illuminate\Support\Facades\Http::response([
                'errorCode' => 0, 'orderStatus' => 2, 'amount' => 123456]),
            'https://bank.test/ecomm/gw/partner/api/v1/refund.do' => \Illuminate\Support\Facades\Http::response(['errorCode' => '0']),
        ]);
        [$order] = $this->payment();
        $client = app(SberbankAcquiringClient::class);
        $key = 'ba95ad47-119b-4d46-883e-36e9865cb938';
        $this->assertTrue($client->registerOrder($order, 1234.56, 'https://shop.test/ok', 'https://shop.test/fail', 'ORD-1', $key)['ok']);
        $this->assertSame(2, $client->getOrderStatusExtended(self::BANK_ID)['orderStatus']);
        $this->assertTrue($client->refundOrder($order, self::BANK_ID, 1234.56, 'refund-test')['ok']);
        \Illuminate\Support\Facades\Http::assertSentCount(3);
        foreach (['register.do', 'getOrderStatusExtended.do', 'refund.do'] as $path) {
            \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->url() === 'https://bank.test/ecomm/gw/partner/api/v1/'.$path
                && $r->hasHeader('Content-Type', 'application/json') && $r['userName'] === 'testMerchant');
        }
    }

    public function test_ecom_registration_uses_the_persisted_idempotency_key(): void
    {
        config(['payment.sberbank_acquiring.username' => 'testMerchant',
            'payment.sberbank_acquiring.password' => 'testPassword',
            'payment.sberbank_acquiring.base_url' => 'https://bank.test']);
        \Illuminate\Support\Facades\Http::fake(['https://bank.test/*' => \Illuminate\Support\Facades\Http::response([
            'errorCode' => '0', 'orderId' => self::BANK_ID, 'formUrl' => 'https://bank.test/pay'])]);
        [$order, $payment] = $this->payment();
        $payment->remote_id = null;
        $payment->save();
        $attempts = app(\App\Services\Payment\SberbankPaymentAttempts::class);
        $attempts->prepare($order, $payment);
        $first = $payment->fresh()->data['sberbank_registration'];
        $attempts->prepare($order, $payment->fresh());
        $this->assertSame($first, $payment->fresh()->data['sberbank_registration']);
        $this->assertNotNull($attempts->config($order, false));
        $this->assertNotNull($attempts->config($order, false));
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r->hasHeader('x-idempotencyKey', $first['key'])
            && $r['orderNumber'] === $first['number']);
    }

    public function test_registration_denied_by_http_auth_can_be_retried_with_a_new_attempt(): void
    {
        config(['payment.sberbank_acquiring.username' => 'testMerchant',
            'payment.sberbank_acquiring.password' => 'testPassword',
            'payment.sberbank_acquiring.base_url' => 'https://bank.test']);
        \Illuminate\Support\Facades\Http::fake([
            '*/register.do' => \Illuminate\Support\Facades\Http::sequence()->push([], 401)->push([
                'errorCode' => '0', 'orderId' => self::BANK_ID, 'formUrl' => 'https://bank.test/pay',
            ]),
        ]);
        [$order, $payment] = $this->payment();
        $payment->remote_id = null;
        $payment->save();
        $attempts = app(\App\Services\Payment\SberbankPaymentAttempts::class);

        $this->assertNull($attempts->config($order, false));
        $this->assertSame('rejected', $payment->fresh()->data['sberbank_registration']['state']);
        $this->assertTrue($attempts->reconcileOrder($order));
        $this->assertNull($attempts->config($order, false));
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        $this->assertNotNull($attempts->config($order, true));
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $latest = $order->fresh()->getLatestPayment();
        $this->assertNotSame($payment->id, $latest->id);
        $this->assertSame(self::BANK_ID, $latest->remote_id);
    }

    public function test_disabled_method_does_not_expose_or_retry_a_bank_form(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        [$order, $payment] = $this->payment();
        $payment->update(['data' => ['sberbank_form_url' => 'https://bank.test/pay']]);
        PaymentMethod::findOrFail($payment->payment_method_id)->update(['is_active' => false]);
        $attempts = app(\App\Services\Payment\SberbankPaymentAttempts::class);

        $this->assertNull($attempts->cachedConfig($order));
        $this->assertNull($attempts->config($order, true));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_production_tls_cannot_be_disabled_for_any_bank_operation(): void
    {
        [$order] = $this->payment();
        config(['payment.sberbank_acquiring.username' => 'testMerchant',
            'payment.sberbank_acquiring.password' => 'testPassword',
            'payment.sberbank_acquiring.base_url' => 'https://bank.test',
            'payment.sberbank_acquiring.verify_ssl' => false]);
        \Illuminate\Support\Facades\Http::fake();
        $this->app->instance('env', 'production');
        try {
            $client = app(SberbankAcquiringClient::class);
            $result = $client->registerOrder($order, 1234.56, 'https://shop.test/ok', 'https://shop.test/fail', 'ORD1', 'ba95ad47-119b-4d46-883e-36e9865cb938');
            $this->assertFalse($result['ok']);
            $this->assertTrue($result['registration_rejected']);
            $this->assertSame([], $client->getOrderStatusExtended(self::BANK_ID));
            $this->assertFalse($client->refundOrder($order, self::BANK_ID, 1234.56, 'refund-test')['ok']);
            \Illuminate\Support\Facades\Http::assertNothingSent();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_transport_rejects_plain_http_and_missing_ca_without_network(): void
    {
        config(['payment.sberbank_acquiring.base_url' => 'http://bank.test',
            'payment.sberbank_acquiring.ca_bundle' => '/nonexistent/sber-ca.pem']);
        $problems = \App\Services\Payment\SberbankConnectionSettings::transportProblems();
        $this->assertCount(2, $problems);
        config(['payment.sberbank_acquiring.base_url' => 'https://bank.test',
            'payment.sberbank_acquiring.ca_bundle' => null, 'payment.sberbank_acquiring.verify_ssl' => true]);
        $this->assertSame(['verify' => true, 'allow_redirects' => false],
            \App\Services\Payment\SberbankConnectionSettings::verifyOptions());
    }

}
