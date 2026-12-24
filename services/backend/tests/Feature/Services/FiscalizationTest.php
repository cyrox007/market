<?php

namespace Tests\Feature\Services;

use App\Jobs\ProcessFiscalReceipt;
use App\Models\Order\Order;
use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\Product\Product;
use App\Services\Fiscalization\Fiscalization;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FiscalizationTest extends TestCase
{
    public function test_a_lost_response_is_reconciled_before_any_resubmission(): void
    {
        $this->configureFerma();
        [$order, $payment] = $this->prepareOrder();
        $this->assertDatabaseCount('fiscal_receipts', 0);

        config(['fiscalization.mode' => 'sberbank']);
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $prepayment = FiscalReceipt::query()->sole();
        $operation = $prepayment->operation;
        $this->assertSame('queued', $prepayment->state);
        $this->assertSame('ferma', $prepayment->provider);
        $this->assertSame([33.33, 33.34, 20, 10], array_column($prepayment->payload['Request']['CustomerReceipt']['Items'], 'Price'));
        $this->assertStringNotContainsString('test@example.com', DB::table('fiscal_receipts')->value('payload'));
        config(['fiscalization.mode' => 'ferma']);

        Http::preventStrayRequests()->fake([
            'ferma.ofd.ru/api/Authorization/CreateAuthToken' => Http::response(['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']]),
            'ferma.ofd.ru/api/kkt/cloud/receipt*' => Http::response([], 503),
            'ferma.ofd.ru/api/kkt/cloud/status*' => Http::response(['Status' => 'Success', 'DataList' => [[
                'ReceiptId' => 'ferma-123',
                'StatusName' => 'CONFIRMED',
                'ReceiptDateUtc' => '2026-05-01T17:00:00',
                'Device' => ['OfdReceiptUrl' => 'https://check.ofd.ru/rec/123'],
            ]]]),
        ]);

        $this->travel(1)->seconds();
        $this->app->call([new ProcessFiscalReceipt($prepayment->id), 'handle']);
        $this->assertSame('checking', $prepayment->fresh()->state);
        $this->travel(2)->minutes();
        $this->app->call([new ProcessFiscalReceipt($prepayment->id), 'handle']);
        $this->assertSame('issued', $prepayment->fresh()->state);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cloud/status?')
            && $request['Request'] === ['InvoiceId' => $operation]);

        config(['fiscalization.mode' => 'sberbank']);
        $service = app(Fiscalization::class);
        $service->payment($payment->fresh());
        $service->handover($order, 42);
        $service->handover($order, 42);
        $this->assertDatabaseCount('fiscal_handover_events', 1);
        $settlement = FiscalReceipt::query()->where('kind', 'settlement')->sole();
        $this->assertSame('ferma', $settlement->provider);
        $this->assertSame(2, $settlement->payload['Request']['CustomerReceipt']['PaymentItems'][0]['PaymentType']);
        $this->assertDatabaseCount('fiscal_receipts', 2);
    }

    public function test_partial_refund_waits_for_bank_confirmation_and_records_a_review(): void
    {
        $this->configureFerma();
        [, $payment] = $this->prepareOrder();
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $refund = PaymentRefund::create([
            'payment_id' => $payment->id,
            'refund_id' => 'bank-refund',
            'amount' => 25,
            'status' => PaymentRefund::STATUS_PENDING,
            'gateway' => 'sberbank_acquiring',
        ]);
        $this->assertDatabaseCount('fiscal_receipts', 1);

        $refund->update(['status' => PaymentRefund::STATUS_COMPLETED]);
        $this->assertDatabaseHas('fiscal_receipts', [
            'kind' => 'refund', 'state' => 'review', 'amount_minor' => 2500,
        ]);
        $this->assertDatabaseHas('staff_notification_events', ['type' => 'fiscalization.review']);
    }

    public function test_default_mode_keeps_payment_flow_independent_of_fiscalization(): void
    {
        Http::fake();
        [, $payment] = $this->prepareOrder();
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $this->assertDatabaseCount('fiscal_receipts', 0);
        Http::assertNothingSent();
    }

    private function configureFerma(): void
    {
        config([
            'fiscalization.mode' => 'ferma', 'fiscalization.live' => true,
            'fiscalization.cutover_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z'),
            'fiscalization.taxation' => 'Common', 'fiscalization.goods_vat' => 'Vat22',
            'fiscalization.services_vat' => 'Vat22', 'fiscalization.settlement_address' => 'https://shop.example.com',
        ]);
    }

    private function prepareOrder(): array
    {
        $gateway = PaymentMethod::create(['name' => 'Сбер', 'code' => 'test-sber', 'gateway' => 'sberbank_acquiring']);
        $order = Order::factory()->create([
            'total' => 130, 'delivery_cost' => 20, 'assembly_cost' => 10, 'contact_email' => 'test@example.com',
        ]);
        $order->items()->create([
            'product_id' => Product::factory()->create()->id, 'quantity' => 3, 'price' => 33.33, 'total' => 100,
        ]);
        $payment = $order->payments()->create([
            'payment_method_id' => $gateway->id, 'currency' => 'RUB', 'amount' => 130, 'status' => 'pending',
        ]);

        return [$order, $payment];
    }
}
