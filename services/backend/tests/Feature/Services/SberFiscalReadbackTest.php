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
        $changed = array_replace($entry, ['payload' => array_replace($entry['payload'], ['shiftNumber' => 99])]);
        $ambiguous = array_replace($entry, ['receiptId' => '822c6862-634c-11ee-8c99-0242ac120005']);
        $conflict = array_replace($ambiguous, ['payload' => array_replace($entry['payload'], ['shiftNumber' => 99])]);
        Http::preventStrayRequests()->fake([
            'ecomtest.sberbank.ru/ecomm/gw/partner/api/ofd/v1/getReceiptStatus' => Http::sequence()
                ->push(['orderId' => 'other-order', 'receipts' => [$entry]])
                ->push(['orderId' => $remote, 'receipts' => [$entry, $refund, $pending, $ambiguous, $conflict]])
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
        $this->assertDatabaseHas('sber_fiscal_documents', ['payment_id' => $payment->id, 'shift_number' => '7', 'amount_minor' => 13000,
            'fiscal_storage_number' => '0012345678901234', 'issued_at_local' => '2023-10-09T15:08:00']);
        $this->assertDatabaseHas('sber_fiscal_documents', ['receipt_type' => 'sell_refund', 'amount_minor' => 2500]);
        $this->travel(31)->minutes();
        $job->handle();
        $this->assertDatabaseCount('sber_fiscal_documents', 2);
        $this->assertSame('7', SberFiscalDocument::where('provider_receipt_id', $entry['receiptId'])->firstOrFail()->shift_number);
        $this->assertSame('external', $intent->fresh()->state);
        $this->assertNull($intent->fresh()->provider_id);
        $this->assertStringNotContainsString('never-stored', SberFiscalDocument::all()->toJson());
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['orderId'] === $remote
            && str_ends_with($request->url(), '/getReceiptStatus'));
    }
}
