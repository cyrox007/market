<?php

namespace Tests\Feature\Services;

use App\Jobs\ReadSberFiscalDocuments;
use App\Models\Order\Order;
use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\PaymentMethod;
use App\Services\Payment\SberPaymentDateReadback;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SberPaymentDateReadbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['fiscalization.mode' => 'off', 'fiscalization.sber_readback_enabled' => true,
            'local_sber.enabled' => false, 'payment.sberbank_acquiring.base_url' => 'https://ecomtest.sberbank.ru',
            'payment.sberbank_acquiring.username' => 'synthetic-only', 'payment.sberbank_acquiring.password' => 'synthetic-only',
            'payment.sberbank_acquiring.verify_ssl' => true]);
    }

    private function payment(string $status = 'paid', ?string $remoteId = null, string $methodCode = 'sber-date-test'): array
    {
        $method = PaymentMethod::firstOrCreate(['code' => $methodCode], ['name' => 'Сбер', 'gateway' => 'sberbank_acquiring']);
        $order = Order::factory()->create(['total' => 130, 'status' => 'assembling', 'cooling_until' => now()->subHours(2)]);
        $payment = $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB',
            'amount' => 130, 'amount_paid' => 130, 'status' => $status, 'remote_id' => $remoteId ?? (string) Str::uuid()]);
        // Fixture represents an existing payment whose immutable fiscal provider
        // was selected when it was first created under Ferma mode.
        DB::table('payments')->where('id', $payment->id)->update(['fiscal_provider' => 'ferma']);
        FiscalReceipt::create(['order_id' => $order->id, 'payment_id' => $payment->id, 'operation' => 'ferma-date-'.$payment->id,
            'provider' => 'ferma', 'kind' => 'prepayment', 'state' => 'issued', 'amount_minor' => 13000,
            'shift_number' => '7', 'receipt_number_in_shift' => '11']);

        return [$order, $payment->fresh()];
    }

    private function bank($payment, int $status = 2): array
    {
        return ['errorCode' => 0, 'orderStatus' => $status, 'orderId' => $payment->remote_id,
            'currency' => '643', 'amount' => 13000, 'paymentAmountInfo' => ['depositedAmount' => 13000],
            'depositedDate' => $payment->created_at->getTimestamp() * 1000];
    }

    public function test_paid_and_refunded_ferma_payments_get_verified_bank_date_only_and_1c_sees_it(): void
    {
        [$paidOrder, $paid] = $this->payment();
        [$refundOrder, $refunded] = $this->payment('refunded');
        $paidHistory = $paid->history()->count();
        $refundedHistory = $refunded->history()->count();
        $this->travel(7)->minutes();
        Http::preventStrayRequests()->fake([
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/v1/getOrderStatusExtended.do' => Http::sequence()
                ->push($this->bank($paid))->push($this->bank($refunded, 4)),
        ]);

        // Existing fiscal command cannot read Ferma-linked Sber receipt data.
        $this->artisan('fiscalization:read-sber-status', ['payment_id' => $paid->id])->assertExitCode(1);
        (new ReadSberFiscalDocuments(0, $paid->id))->handle();
        Http::assertNothingSent();

        foreach ([[$paidOrder, $paid], [$refundOrder, $refunded]] as [$order, $payment]) {
            $this->artisan('fiscalization:read-sber-payment-date', ['order_id' => $order->id, 'payment_id' => $payment->id])
                ->expectsOutputToContain('"result":"stored"')->assertExitCode(0);
            $fresh = $payment->fresh();
            $this->assertSame($payment->created_at->utc()->format('Y-m-d H:i:s'), $fresh->bank_paid_at);
            $this->assertSame($payment->getRawOriginal('status'), $fresh->getRawOriginal('status'));
            $this->assertSame($payment->getRawOriginal('updated_at'), $fresh->getRawOriginal('updated_at'));
            $this->assertSame('ferma', $fresh->fiscal_provider);
            $this->assertSame($order->status, $order->fresh()->status);
            $this->assertSame($order->exported_to_1c, $order->fresh()->exported_to_1c);
            $this->assertSame($order->payment_exported_to_1c, $order->fresh()->payment_exported_to_1c);
            $this->artisan('fiscalization:read-sber-payment-date', ['order_id' => $order->id, 'payment_id' => $payment->id])
                ->expectsOutputToContain('"result":"already_known"')->assertExitCode(0);
        }
        $this->assertSame($paidHistory, $paid->history()->count());
        $this->assertSame($refundedHistory, $refunded->history()->count());
        $this->assertDatabaseCount('fiscal_receipts', 2);
        $this->assertDatabaseCount('sber_fiscal_documents', 0);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getOrderStatusExtended.do')
            && $request['orderId'] === $paid->remote_id);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getOrderStatusExtended.do')
            && $request['orderId'] === $refunded->remote_id);

        $token = 'synthetic-1c-bank-date-token-123456789';
        config(['onec_orders_read.enabled' => true, 'onec_orders_read.token' => $token]);
        $this->withHeader('X-1C-Orders-Token', $token)->getJson('/api/v1/integration/1c/orders?order_id='.$paidOrder->id)
            ->assertOk()->assertJsonPath('data.0.payment.transactions.0.paid_at_source', 'bank_deposited_date')
            ->assertJsonPath('data.0.payment.transactions.0.bank_paid_at', $paid->created_at->utc()->startOfSecond()->toISOString())
            ->assertJsonCount(1, 'data.0.fiscal_receipts')
            ->assertJsonPath('data.0.fiscal_receipts.0.provider', 'ferma')
            ->assertJsonPath('data.0.fiscal_receipts.0.shift_number', '7');
    }

    public static function mismatches(): array
    {
        return [
            'amount' => [['amount' => 12000]],
            'deposit' => [['paymentAmountInfo' => ['depositedAmount' => 12000]]],
            'order' => [['orderId' => 'wrong-order']],
            'echoed attributes' => [['attributes' => [['name' => 'mdOrder', 'value' => 'wrong-order']]]],
            'currency' => [['currency' => '840']],
            'unconfirmed status' => [['orderStatus' => 1]],
            'provider error' => [['errorCode' => 5]],
            'missing date' => [['depositedDate' => null]],
        ];
    }

    #[DataProvider('mismatches')]
    public function test_unverified_provider_date_is_not_stored(array $changes): void
    {
        [$order, $payment] = $this->payment();
        $this->travel(7)->minutes();
        Http::preventStrayRequests()->fake([
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/v1/getOrderStatusExtended.do' => Http::response(array_replace($this->bank($payment), $changes)),
        ]);
        $this->assertSame('unconfirmed', app(SberPaymentDateReadback::class)->read($order->id, $payment->id));
        $this->assertNull($payment->fresh()->bank_paid_at);
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
        $this->assertDatabaseCount('sber_fiscal_documents', 0);
        Http::assertSentCount(1);
    }

    public function test_wrong_order_duplicate_bank_binding_and_disabled_config_do_not_call_bank(): void
    {
        [$order, $payment] = $this->payment();
        $this->travel(7)->minutes();
        Http::preventStrayRequests()->fake();
        $service = app(SberPaymentDateReadback::class);
        $this->assertSame('unbound', $service->read($order->id + 10000, $payment->id));
        config(['fiscalization.sber_readback_enabled' => false]);
        $this->assertSame('disabled', $service->read($order->id, $payment->id));
        config(['fiscalization.sber_readback_enabled' => true]);
        // The database prevents duplicate IDs within a payment method;
        // two distinct Sber methods can still have an ambiguous remote ID.
        $this->payment('paid', $payment->remote_id, 'sber-date-test-second');
        $this->assertSame('unbound', $service->read($order->id, $payment->id));
        Http::assertNothingSent();
    }

    public function test_already_recorded_date_is_never_overwritten_after_concurrent_read(): void
    {
        [$order, $payment] = $this->payment();
        $this->travel(7)->minutes();
        $known = $payment->created_at->copy()->addMinute()->utc()->format('Y-m-d H:i:s');
        Http::preventStrayRequests()->fake([
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/v1/getOrderStatusExtended.do' => function () use ($payment, $known) {
                DB::table('payments')->where('id', $payment->id)->update(['bank_paid_at' => $known]);

                return Http::response($this->bank($payment));
            },
        ]);
        $service = app(SberPaymentDateReadback::class);
        $this->assertSame('already_known', $service->read($order->id, $payment->id));
        $this->assertSame($known, $payment->fresh()->bank_paid_at);
        $this->assertSame('already_known', $service->read($order->id, $payment->id));
        Http::assertSentCount(1);
    }
}
