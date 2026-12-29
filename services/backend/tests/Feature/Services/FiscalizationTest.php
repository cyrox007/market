<?php

namespace Tests\Feature\Services;

use App\Filament\Pages\FiscalizationPage;
use App\Jobs\ProcessFiscalReceipt;
use App\Models\Order\Order;
use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\FiscalSettings;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\Fiscalization\Fiscalization;
use App\Services\Fiscalization\ConnectionSettings;
use App\Services\Fiscalization\Ferma;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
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
            'ferma.ofd.ru/api/kkt/cloud/status*' => Http::response(['Status' => 'Success', 'Data' => [
                // Ferma exact status may omit both echoed IDs.
                'StatusName' => 'CONFIRMED',
                'ReceiptDateUtc' => '2026-05-01T17:00:00',
                'Device' => ['OfdReceiptUrl' => 'https://check.ofd.ru/rec/123',
                    'RNM' => '0000000005035122', 'FN' => '9999078902013948', 'FDN' => 783,
                    'FPD' => '1837776948', 'ShiftNumber' => 188, 'ReceiptNumInShift' => 10],
            ]]),
        ]);

        $this->travel(1)->seconds();
        $this->app->call([new ProcessFiscalReceipt($prepayment->id), 'handle']);
        $this->assertSame('checking', $prepayment->fresh()->state);
        $this->travel(2)->minutes();
        $this->app->call([new ProcessFiscalReceipt($prepayment->id), 'handle']);
        $this->assertSame('issued', $prepayment->fresh()->state);
        $this->assertNull($prepayment->fresh()->provider_id);
        $this->assertSame('0000000005035122', $prepayment->fresh()->cash_register_number);
        $this->assertSame('188', $prepayment->fresh()->shift_number);
        $this->assertSame('10', $prepayment->fresh()->receipt_number_in_shift);
        $this->assertSame('9999078902013948', $prepayment->fresh()->fiscal_storage_number);
        $this->assertSame('783', $prepayment->fresh()->fiscal_document_number);
        $this->assertSame('1837776948', $prepayment->fresh()->fiscal_sign);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cloud/status?')
            && $request['Request'] === ['InvoiceId' => $operation]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cloud/receipt?')
            && array_keys($request->data()) === ['Request']);

        config(['fiscalization.mode' => 'sberbank']);
        $service = app(Fiscalization::class);
        $service->payment($payment->fresh());
        $service->handover($order, 42);
        $service->handover($order, 42);
        $this->assertDatabaseCount('fiscal_fulfillments', 1);
        $settlement = FiscalReceipt::query()->where('kind', 'settlement')->sole();
        $this->assertSame('ferma', $settlement->provider);
        $this->assertSame(2, $settlement->payload['Request']['CustomerReceipt']['PaymentItems'][0]['PaymentType']);
        $this->assertDatabaseCount('fiscal_receipts', 2);
    }

    public function test_previously_issued_ferma_receipt_is_enriched_once_and_rejects_conflicts(): void
    {
        config(['fiscalization.ferma_readback_enabled' => true, 'fiscalization.login' => 'synthetic',
            'fiscalization.password' => 'synthetic', 'local_sber.enabled' => false]);
        [$order, $payment] = $this->prepareOrder();
        $receipt = FiscalReceipt::create(['order_id' => $order->id, 'payment_id' => $payment->id, 'operation' => 'historical-ferma',
            'provider' => 'ferma', 'kind' => 'prepayment', 'state' => 'issued', 'amount_minor' => 13000,
            'provider_id' => 'receipt-known', 'issued_at' => '2026-05-01 14:00:00']);
        $base = ['StatusName' => 'CONFIRMED', 'ReceiptDateUtc' => '2026-05-01T17:00:00',
            'Device' => ['ShiftNumber' => '007', 'ReceiptNumInShift' => '001']];
        Http::preventStrayRequests()->fake([
            'ferma.ofd.ru/api/Authorization/CreateAuthToken' => Http::response(['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']]),
            'ferma.ofd.ru/api/kkt/cloud/status*' => Http::sequence()
                ->push(['Status' => 'Success', 'Data' => $base + ['ReceiptId' => 'wrong']])
                ->push(['Status' => 'Success', 'Data' => $base])
                ->push(['Status' => 'Success', 'Data' => array_replace($base, ['Device' => ['ShiftNumber' => '999', 'FDN' => 88]])])
                ->push(['Status' => 'Success', 'Data' => array_replace($base, ['Device' => ['ShiftNumber' => '007', 'FDN' => 88]])]),
        ]);
        $job = new \App\Jobs\ReadFermaFiscalMetadata($receipt->id);
        $this->app->call([$job, 'handle']);
        $this->assertNull($receipt->fresh()->shift_number);
        $this->travel(31)->minutes();
        $this->app->call([$job, 'handle']);
        $this->assertSame('007', $receipt->fresh()->shift_number);
        $this->travel(31)->minutes();
        $this->app->call([$job, 'handle']);
        $this->assertNull($receipt->fresh()->fiscal_document_number);
        $this->assertSame('007', $receipt->fresh()->shift_number);
        $this->travel(31)->minutes();
        $this->app->call([$job, 'handle']);
        $this->assertSame('88', $receipt->fresh()->fiscal_document_number);
        $this->assertSame('issued', $receipt->fresh()->state);
        $this->assertSame('receipt-known', $receipt->fresh()->provider_id);
        $this->assertDatabaseCount('fiscal_receipts', 1);
        Http::assertSentCount(8);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/cloud/receipt'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/cloud/status?')
            && $request['Request'] === ['ReceiptId' => 'receipt-known']);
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

    public function test_split_payment_fulfillment_and_partial_refund_use_the_frozen_lines(): void
    {
        $this->configureFerma();
        [$order, $payment] = $this->prepareOrder();
        $service = app(Fiscalization::class);
        $position = 'item-'.$order->items()->sole()->id;
        $payment->update(['status' => 'partially_paid', 'amount_paid' => 50]);
        $draft = FiscalReceipt::query()->sole();
        $this->assertSame('review', $draft->state);
        $this->assertRejected(fn () => $service->prepare($draft, ['assembly' => 5000], 5));
        $this->assertDatabaseCount('fiscal_receipts', 1);
        $part = $service->prepare($draft, [$position => 5000], 5);
        $this->assertSame('superseded', $draft->fresh()->state);
        $this->assertSame(2, $part->payload['Request']['CustomerReceipt']['Items'][0]['PaymentMethod']);
        $this->assertSame('CalculatedVat22122', $part->payload['Request']['CustomerReceipt']['Items'][0]['Vat']);
        $this->assertRejected(fn () => $service->prepare($draft, [$position => 5000], 5));
        $this->issue($part);

        // Repriced catalogue and subsequent bank replays cannot alter the frozen allocation.
        DB::table('order_items')->where('order_id', $order->id)->update(['name' => 'Другое название', 'total' => 200]);
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $rest = FiscalReceipt::query()->where('operation', 'market-prepayment-'.$payment->id.'-13000')->sole();
        $this->assertSame(8000, $rest->amount_minor);
        $this->assertSame(1666, $rest->payload['allocation'][$position]);
        $this->assertNotSame('Другое название', $rest->payload['Request']['CustomerReceipt']['Items'][0]['Label']);
        $service->payment($payment->fresh());
        $this->assertDatabaseCount('fiscal_receipts', 3);
        $this->issue($rest);

        $service->handover($order, 5, 'delivery');
        $service->handover($order, 5, 'delivery');
        $delivery = FiscalReceipt::query()->where('kind', 'settlement')->sole();
        $this->assertSame(12000, $delivery->amount_minor);
        $this->assertArrayNotHasKey('assembly', $delivery->payload['allocation']);
        $this->issue($delivery);
        $this->travel(1)->day();
        $service->handover($order, 5, 'assembly');
        $this->assertDatabaseCount('fiscal_fulfillments', 2);
        $assembly = FiscalReceipt::query()->where('kind', 'settlement')->where('amount_minor', 1000)->sole();
        $this->assertSame(['assembly' => 1000], $assembly->payload['allocation']);

        $refund = PaymentRefund::create([
            'payment_id' => $payment->id, 'refund_id' => 'partial', 'amount' => 33.33,
            'gateway' => 'sberbank_acquiring', 'status' => PaymentRefund::STATUS_PENDING,
        ]);
        $this->assertDatabaseMissing('fiscal_receipts', ['kind' => 'refund']);
        $refund->update(['status' => PaymentRefund::STATUS_COMPLETED]);
        $return = FiscalReceipt::query()->where('kind', 'refund')->sole();
        $replacement = $service->prepare($return, [$position => 3333], 5);
        $this->assertSame('IncomeReturn', $replacement->payload['Request']['Type']);
        $this->assertSame(4, $replacement->payload['Request']['CustomerReceipt']['Items'][0]['PaymentMethod']);
        $this->assertSame('Vat22', $replacement->payload['Request']['CustomerReceipt']['Items'][0]['Vat']);
        $refund->update(['comment' => 'Повторная сверка']);
        $this->assertDatabaseCount('payment_refunds', 1);
        Http::preventStrayRequests()->fake([]);
        Http::assertNothingSent();
    }

    public function test_transfer_can_settle_partial_advance_and_the_later_capture_pays_the_balance(): void
    {
        $this->configureFerma();
        [$order, $payment] = $this->prepareOrder();
        $service = app(Fiscalization::class);
        $position = 'item-'.$order->items()->sole()->id;
        $payment->update(['status' => 'partially_paid', 'amount_paid' => 50]);
        $advance = $service->prepare(FiscalReceipt::query()->sole(), [$position => 5000], 5);
        $this->issue($advance);

        $service->handover($order, 5, 'delivery');
        $handover = FiscalReceipt::query()->where('kind', 'settlement')->sole();
        $this->assertSame([['PaymentType' => 2, 'Sum' => 50], ['PaymentType' => 3, 'Sum' => 70]],
            $handover->payload['Request']['CustomerReceipt']['PaymentItems']);
        $this->assertSame([5, 6, 6], array_values($handover->payload['methods']));
        $this->issue($handover);
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $remaining = FiscalReceipt::query()->where('operation', 'market-prepayment-'.$payment->id.'-13000')->sole();
        $this->assertSame(8000, $remaining->amount_minor);
        $this->assertSame(7, $remaining->payload['methods'][$position]);
        $this->assertSame(1, $remaining->payload['methods']['assembly']);
    }

    public function test_recovery_requires_verified_failure_and_preserves_the_original_attempt(): void
    {
        $this->configureFerma();
        [$order, $payment] = $this->prepareOrder();
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $original = FiscalReceipt::query()->sole();
        $original->update(['state' => 'review', 'reason' => 'ferma_kkt_error', 'provider_id' => 'rejected', 'checks' => 3]);
        $originalPayload = $original->payload;
        config(['fiscalization.settlement_address' => 'https://correct.example.com']);
        $failure = ['ReceiptId' => 'rejected', 'StatusCode' => 3, 'StatusName' => 'KKT_ERROR'];
        $auth = ['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']];
        Http::preventStrayRequests()->fake([
            'ferma.ofd.ru/api/Authorization/CreateAuthToken' => Http::response($auth),
            'ferma.ofd.ru/api/kkt/cloud/status*' => Http::sequence()
                ->push(['Status' => 'Success', 'DataList' => [$failure, $failure]])
                ->push(['Status' => 'Success', 'DataList' => [$failure + ['Device' => ['FDN' => '123']]]])
                ->push(['Status' => 'Success', 'DataList' => [$failure]])
                ->push(['Status' => 'Success', 'DataList' => [$failure]]),
        ]);
        $service = app(Fiscalization::class);
        $this->assertRejected(fn () => $service->recoverRejected($original, 42));
        $this->assertRejected(fn () => $service->recoverRejected($original, 42));
        $this->assertDatabaseCount('fiscal_receipts', 1);
        $replacement = $service->recoverRejected($original, 42);
        $this->assertSame($original->id, $replacement->supersedes_id);
        $this->assertSame(42, $replacement->prepared_by);
        $this->assertNotSame($original->operation, $replacement->operation);
        $this->assertSame('https://correct.example.com', $replacement->payload['Request']['CustomerReceipt']['BillAddress']);
        $this->assertSame($originalPayload, $original->fresh()->payload);
        $this->assertSame('superseded', $original->fresh()->state);
        $this->assertRejected(fn () => $service->recoverRejected($original, 42));
        $this->assertDatabaseCount('fiscal_receipts', 2);

        config(['fiscalization.live' => false]);
        $this->travel(1)->seconds();
        $this->app->call([new ProcessFiscalReceipt($replacement->id), 'handle']);
        $this->assertSame('queued', $replacement->fresh()->state);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/cloud/receipt'));
    }

    public function test_document_not_found_allows_one_retry_with_the_same_invoice(): void
    {
        $this->configureFerma();
        [, $payment] = $this->prepareOrder();
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $receipt = FiscalReceipt::query()->sole();
        Http::preventStrayRequests()->fake([
            'ferma.ofd.ru/api/Authorization/CreateAuthToken' => Http::response(['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']]),
            'ferma.ofd.ru/api/kkt/cloud/receipt*' => Http::sequence()->push([], 503)
                ->push(['Status' => 'Success', 'Data' => ['ReceiptId' => 'retry-id']]),
            'ferma.ofd.ru/api/kkt/cloud/status*' => Http::sequence()
                ->push(['Status' => 'Failed', 'Error' => ['Code' => 1004]], 404)
                ->push(['Status' => 'Success', 'Data' => ['StatusName' => 'CONFIRMED', 'InvoiceId' => $receipt->operation]]),
        ]);
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $this->travel(2)->minutes();
            $this->app->call([new ProcessFiscalReceipt($receipt->id), 'handle']);
        }
        $this->assertSame('issued', $receipt->fresh()->state);
        $this->assertSame('retry-id', $receipt->fresh()->provider_id);
        $attempts = Http::recorded(fn (Request $request) => str_contains($request->url(), '/cloud/receipt?'));
        $this->assertCount(2, $attempts);
        foreach ($attempts as [$request]) {
            $this->assertSame($receipt->operation, $request['Request']['InvoiceId']);
        }
    }

    public function test_explicit_validation_rejection_can_be_reissued_after_verifying_absence(): void
    {
        $this->configureFerma();
        [, $payment] = $this->prepareOrder();
        $payment->update(['status' => 'paid', 'amount_paid' => 130]);
        $receipt = FiscalReceipt::query()->sole();
        Http::preventStrayRequests()->fake([
            'ferma.ofd.ru/api/Authorization/CreateAuthToken' => Http::response(['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']]),
            'ferma.ofd.ru/api/kkt/cloud/receipt*' => Http::response(['Status' => 'Failed', 'Error' => ['Code' => 1010]], 400),
            'ferma.ofd.ru/api/kkt/cloud/status*' => Http::sequence()
                ->push(['Status' => 'Success', 'Data' => ['StatusName' => 'CONFIRMED', 'InvoiceId' => $receipt->operation]])
                ->push(['Status' => 'Failed', 'Error' => ['Code' => 1004]], 404),
        ]);
        $this->travel(1)->second();
        $this->app->call([new ProcessFiscalReceipt($receipt->id), 'handle']);
        $receipt->refresh();
        $this->assertSame('ferma_validation_rejected', $receipt->reason);
        $service = app(Fiscalization::class);
        $this->assertRejected(fn () => $service->recoverRejected($receipt, 42));
        $this->assertDatabaseCount('fiscal_receipts', 1);
        $replacement = $service->recoverRejected($receipt, 42);
        $this->assertSame('queued', $replacement->state);
        $this->assertSame('superseded', $receipt->fresh()->state);
        $this->assertNotSame($receipt->operation, $replacement->operation);
    }

    public function test_sandbox_client_uses_only_demo_host_and_requires_an_isolated_database(): void
    {
        Http::preventStrayRequests()->fake([
            'ferma-test.ofd.ru/api/Authorization/CreateAuthToken' => Http::response(['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']]),
            'ferma-test.ofd.ru/api/kkt/cloud/stats/cashboxes/extended*' => Http::response(['Status' => 'Success', 'Data' => []]),
        ]);
        $ferma = Ferma::forSandbox();
        $this->assertSame([], $ferma->health()['Data']);
        Http::assertSentCount(2);
        config(['database.connections.sqlite.database' => 'persisted-test.sqlite']);
        try {
            $ferma->health();
            $this->fail('The sandbox client must reject a persistent database.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('ferma_request_failed', $failure->getMessage());
        }
        Http::assertSentCount(2);
    }

    public function test_bundle_receipt_uses_saved_component_prices_and_service_costs(): void
    {
        $this->configureFerma();
        $first = Product::factory()->create(['name' => 'Первый модуль']);
        $second = Product::factory()->create(['name' => 'Второй модуль']);
        $componentSnapshot = ['bundle_id' => $first->id, 'primary_sku_id' => $first->id, 'bundle_quantity' => 1];
        $order = Order::factory()->create([
            'total' => 130, 'delivery_cost' => 20, 'assembly_cost' => 10, 'contact_email' => 'test@example.com',
            'bundle_snapshot' => $componentSnapshot,
        ]);
        foreach ([[$first, 70], [$second, 30]] as [$product, $price]) {
            $order->items()->create([
                'product_id' => $product->id, 'quantity' => 1, 'price' => $price, 'total' => $price,
                'pricing_snapshot' => ['bundle' => $componentSnapshot],
            ]);
            $product->update(['price' => 9000]);
        }
        $gateway = PaymentMethod::create(['name' => 'Сбер', 'code' => 'test-sber', 'gateway' => 'sberbank_acquiring']);
        $order->payments()->create([
            'payment_method_id' => $gateway->id, 'currency' => 'RUB',
            'amount' => 130, 'amount_paid' => 130, 'status' => 'paid',
        ]);

        $receipt = $order->fiscalReceipts()->sole();
        $items = $receipt->payload['Request']['CustomerReceipt']['Items'];
        $this->assertSame(['Первый модуль', 'Второй модуль', 'Доставка', 'Сборка'], array_column($items, 'Label'));
        $this->assertSame([70, 30, 20, 10], array_column($items, 'Amount'));
    }

    public function test_admin_settings_are_encrypted_and_do_not_enable_live_receipts(): void
    {
        $settings = app(ConnectionSettings::class);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Livewire::test(FiscalizationPage::class)->callAction('settings', [
            'inn' => '4823025960', 'device_id' => 12, 'mode' => 'ferma', 'taxation' => 'Common',
            'goods_vat' => 'Vat22', 'services_vat' => 'Vat22', 'settlement_address' => 'https://shop.example.com',
            'cutover_at' => '2026-05-01T12:00:00+03:00', 'login' => 'new-login', 'password' => 'new-password',
        ])->assertHasNoActionErrors();
        Livewire::test(FiscalizationPage::class)->assertSuccessful()->assertDontSee('new-password')->assertDontSee('new-login');
        $visible = (new FiscalizationPage)->publicSettings();
        $this->assertArrayNotHasKey('login', $visible);
        $this->assertArrayNotHasKey('password', $visible);
        $this->assertStringNotContainsString('new-password', DB::table('fiscal_settings')->value('settings'));
        $this->assertSame($admin->id, FiscalSettings::findOrFail(1)->updated_by);
        $this->assertSame('off', Fiscalization::mode());
        $this->assertSame('new-password', $settings->all()['password']);
        $this->assertRejected(fn () => $settings->save(array_replace($visible, ['inn' => '123']), 7));

        Http::preventStrayRequests()->fake([
            'ferma.ofd.ru/api/Authorization/CreateAuthToken' => Http::response(['Status' => 'Success', 'Data' => ['AuthToken' => 'fake']]),
            'ferma.ofd.ru/api/kkt/cloud/stats/cashboxes/extended*' => Http::response(['Status' => 'Success', 'Data' => [['kktState' => 'Готова']]]),
        ]);
        $this->assertSame('Готова', app(Ferma::class)->health()['Data'][0]['kktState']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['Login'] === 'new-login');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/cloud/receipt'));
    }

    public function test_settings_page_requires_cash_register_administrator_role(): void
    {
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin_sv'));
        Livewire::test(FiscalizationPage::class)->assertForbidden();
    }

    private function issue(FiscalReceipt $receipt): void
    {
        $receipt->update(['state' => 'issued', 'issued_at' => now(), 'next_check_at' => null]);
    }

    private function assertRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('The fiscal operation should have been rejected.');
        } catch (ValidationException $failure) {
            $this->assertNotEmpty($failure->errors());
        }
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
