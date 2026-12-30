<?php

namespace Tests\Feature\Services;

use App\Jobs\ReadSberFiscalDocuments;
use App\Models\Order\Order;
use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\SberFiscalDocument;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SberFiscalReadbackTest extends TestCase
{
    public function test_readback_is_opt_in_bound_and_immutable_even_with_multiple_documents(): void
    {
        config(['fiscalization.sber_readback_enabled' => false, 'local_sber.enabled' => false,
            'payment.sberbank_acquiring.base_url' => 'https://ecomtest.sberbank.ru',
            'payment.sberbank_acquiring.username' => 'synthetic-only',
            'payment.sberbank_acquiring.password' => 'synthetic-only',
            'payment.sberbank_acquiring.verify_ssl' => true]);
        $method = PaymentMethod::create(['name' => 'Сбер', 'code' => 'sber-readback-test', 'gateway' => 'sberbank_acquiring']);
        $order = Order::factory()->create(['total' => 130]);
        $remote = 'a67b0ced-c9a4-4cfb-bce3-b9595afaafc1';
        $payment = $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB',
            'amount' => 130, 'status' => 'paid', 'amount_paid' => 130, 'remote_id' => $remote]);
        $intent = FiscalReceipt::create(['order_id' => $order->id, 'payment_id' => $payment->id,
            'operation' => 'sber-test', 'provider' => 'sberbank', 'kind' => 'prepayment', 'state' => 'external', 'amount_minor' => 13000]);
        $this->travel(7)->minutes();
        $entry = [
            'receiptId' => '822c6862-634c-11ee-8c99-0242ac120002', 'receiptStatus' => 3,
            'receiptType' => 'sell', 'operationType' => 'AUTHORIZATION',
            'payload' => ['total' => 13000, 'fnNumber' => '0012345678901234', 'fiscalDocumentNumber' => 25,
                'fiscalDocumentAttribute' => 12345678, 'fiscalReceiptNumber' => 5, 'shiftNumber' => 7,
                'ecrRegistrationNumber' => '0000000005035122', 'receiptDatetime' => '09.10.2023 15:08:00',
                'ofdReceiptUrl' => 'https://check.ofd.ru/fiscal', 'cardNumber' => 'never-stored', 'email' => 'never-stored'],
        ];
        $refund = array_replace($entry, ['receiptId' => '822c6862-634c-11ee-8c99-0242ac120003',
            'receiptType' => 'sell_refund', 'payload' => array_replace($entry['payload'], ['total' => 2500, 'fiscalDocumentNumber' => 26])]);
        $pending = array_replace($entry, ['receiptId' => '822c6862-634c-11ee-8c99-0242ac120004', 'receiptStatus' => 2]);
        $missing = $entry;
        unset($missing['payload']['shiftNumber']);
        $changed = array_replace($entry, ['payload' => array_replace($entry['payload'], ['shiftNumber' => 99])]);
        $ambiguous = array_replace($entry, ['receiptId' => '822c6862-634c-11ee-8c99-0242ac120005']);
        $conflict = array_replace($ambiguous, ['payload' => array_replace($entry['payload'], ['shiftNumber' => 99])]);
        Http::preventStrayRequests()->fake([
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/v1/getOrderStatusExtended.do' => Http::response([
                'errorCode' => 0, 'orderStatus' => 2, 'orderId' => $remote, 'currency' => '643',
                'amount' => 13000, 'depositedDate' => $payment->created_at->getTimestamp() * 1000,
            ]),
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/ofd/v1/getReceiptStatus' => Http::sequence()
                ->push(['orderId' => 'other-order', 'receipts' => [$entry]])
                ->push(['orderId' => $remote, 'receipts' => [$missing, $refund, $pending, $ambiguous, $conflict]])
                ->push(['orderId' => $remote, 'receipts' => [$entry, $refund]])
                ->push(['orderId' => $remote, 'receipts' => [$changed, $refund]]),
        ]);
        $job = new ReadSberFiscalDocuments($intent->id);
        $job->handle();
        Http::assertNothingSent();
        config(['fiscalization.sber_readback_enabled' => true]);
        $job->handle();
        $this->assertDatabaseCount('sber_fiscal_documents', 0);
        $this->travel(31)->minutes();
        $job->handle();
        $this->assertDatabaseCount('sber_fiscal_documents', 2);
        $this->assertDatabaseHas('sber_fiscal_documents', ['payment_id' => $payment->id, 'shift_number' => null, 'amount_minor' => 13000,
            'fiscal_storage_number' => '0012345678901234', 'issued_at_local' => '2023-10-09T15:08:00']);
        $this->assertDatabaseHas('sber_fiscal_documents', ['receipt_type' => 'sell_refund', 'amount_minor' => 2500]);
        $this->travel(31)->minutes();
        $job->handle();
        $this->assertDatabaseCount('sber_fiscal_documents', 2);
        $this->assertSame('7', SberFiscalDocument::where('provider_receipt_id', $entry['receiptId'])->firstOrFail()->shift_number);
        $this->travel(31)->minutes();
        $job->handle();
        $this->assertSame('7', SberFiscalDocument::where('provider_receipt_id', $entry['receiptId'])->firstOrFail()->shift_number);
        $this->assertSame($payment->created_at->utc()->format('Y-m-d H:i:s'), $payment->fresh()->bank_paid_at);
        $this->assertSame('external', $intent->fresh()->state);
        $this->assertNull($intent->fresh()->provider_id);
        $this->assertStringNotContainsString('never-stored', SberFiscalDocument::all()->toJson());
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['orderId'] === $remote
            && str_ends_with($request->url(), '/getReceiptStatus'));
    }

    public function test_confirmed_payment_without_local_fiscal_intent_can_reconcile_read_only_and_retry(): void
    {
        config(['fiscalization.mode' => 'off', 'fiscalization.sber_readback_enabled' => true, 'local_sber.enabled' => false,
            'payment.sberbank_acquiring.base_url' => 'https://ecomtest.sberbank.ru',
            'payment.sberbank_acquiring.username' => 'synthetic-only', 'payment.sberbank_acquiring.password' => 'synthetic-only',
            'payment.sberbank_acquiring.verify_ssl' => true]);
        $method = PaymentMethod::create(['name' => 'Сбер', 'code' => 'sber-historical-test', 'gateway' => 'sberbank_acquiring']);
        $order = Order::factory()->create(['total' => 130]);
        $remote = 'a67b0ced-c9a4-4cfb-bce3-b9595afaafc1';
        $payment = $order->payments()->create(['payment_method_id' => $method->id, 'currency' => 'RUB',
            'amount' => 130, 'status' => 'paid', 'amount_paid' => 130, 'remote_id' => $remote]);
        $history = $payment->history()->count();
        $orderStatus = $order->status;
        $deposited = $payment->created_at->utc()->format('Y-m-d H:i:s');
        $bank = ['errorCode' => 0, 'orderStatus' => 2, 'orderId' => $remote, 'currency' => '643',
            'amount' => 13000, 'depositedDate' => $payment->created_at->getTimestamp() * 1000];
        Http::preventStrayRequests()->fake([
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/v1/getOrderStatusExtended.do' => Http::sequence()
                ->push(array_replace($bank, ['amount' => 12000]))->push($bank),
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/ofd/v1/getReceiptStatus' => Http::response(['orderId' => $remote, 'receipts' => []]),
        ]);
        $this->travel(7)->minutes();
        $job = new ReadSberFiscalDocuments(0, $payment->id);
        $job->handle();
        $this->assertNull($payment->fresh()->bank_paid_at);
        $this->assertEquals(1, $payment->fresh()->sber_readback_checks);
        $job->handle(); // same time: no additional reads
        Http::assertSentCount(2);
        $this->travel(31)->minutes();
        $job->handle();
        $this->assertSame($deposited, $payment->fresh()->bank_paid_at);
        $this->assertEquals(2, $payment->fresh()->sber_readback_checks);
        $this->assertSame($history, $payment->history()->count());
        $this->assertSame($orderStatus, $order->fresh()->status);
        $this->assertSame('paid', $payment->fresh()->getRawOriginal('status'));
        $this->assertDatabaseCount('fiscal_receipts', 0);
        $this->assertDatabaseCount('sber_fiscal_documents', 0);
        Http::assertSentCount(4);
        // A completed bounded cycle does not read indefinitely; one exact
        // operator reconciliation can re-open the budget for a legacy payment.
        $old = now()->subDays(2);
        \Illuminate\Support\Facades\DB::table('payments')->where('id', $payment->id)->update([
            'sber_readback_checks' => 12, 'sber_readback_next_at' => now()->subMinute(),
            'sber_readback_basis_at' => $old, 'updated_at' => $old,
        ]);
        $job->handle();
        Http::assertSentCount(4);
        \Illuminate\Support\Facades\Queue::fake();
        $this->artisan('fiscalization:read-sber-status', ['payment_id' => $payment->id])->assertExitCode(0);
        \Illuminate\Support\Facades\Queue::assertPushed(ReadSberFiscalDocuments::class,
            fn ($queued) => $queued->historicalPaymentId === $payment->id);
        $job->handle();
        Http::assertSentCount(5);
        $this->assertSame($deposited, $payment->fresh()->bank_paid_at);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/doReceipt') || str_contains($request->url(), '/retryReceipt'));
    }
}
