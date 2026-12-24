<?php

declare(strict_types=1);

use App\Jobs\ProcessFiscalReceipt;
use App\Models\Order\Order;
use App\Models\Payment\FiscalReceipt;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\Product\Product;
use App\Services\Fiscalization\Ferma;
use App\Services\Fiscalization\FermaValidationRejection;
use App\Services\Fiscalization\Fiscalization;
use App\Services\Fiscalization\ReceiptPayload;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';

foreach (['LOGIN', 'PASSWORD', 'INN', 'DEVICE_ID'] as $key) {
    if (getenv('FERMA_DEMO_'.$key) === false || getenv('FERMA_DEMO_'.$key) === '') {
        fwrite(STDERR, "Missing test setting: FERMA_DEMO_$key\n");
        exit(2);
    }
}

$environment = [
    'APP_ENV' => 'testing',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/ferma-'.bin2hex(random_bytes(12)).'.php',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array',
    'QUEUE_CONNECTION' => 'database',
    'SESSION_DRIVER' => 'array',
    'FISCAL_LIVE' => 'false',
    'LOCAL_SBER_SIMULATOR_ENABLED' => 'false',
];
foreach ($environment as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.': '.$failure->getMessage().PHP_EOL);
    exit(1);
});

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.url' => null,
    'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array',
    'queue.default' => 'database',
    'mail.default' => 'array',
    'activity_audit.enabled' => false,
    'staff_notifications.mail_enabled' => false,
    'local_sber.enabled' => false,
    'fiscalization.mode' => 'ferma',
    'fiscalization.live' => true,
    'fiscalization.cutover_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z'),
    'fiscalization.login' => getenv('FERMA_DEMO_LOGIN'),
    'fiscalization.password' => getenv('FERMA_DEMO_PASSWORD'),
    'fiscalization.inn' => getenv('FERMA_DEMO_INN'),
    'fiscalization.device_id' => (int) getenv('FERMA_DEMO_DEVICE_ID'),
    'fiscalization.taxation' => getenv('FERMA_DEMO_TAXATION') ?: 'Common',
    'fiscalization.goods_vat' => 'Vat22',
    'fiscalization.services_vat' => 'Vat22',
    'fiscalization.settlement_address' => 'https://example.com',
]);

$app->instance(Ferma::class, Ferma::forSandbox());
$dropNextResponse = false;
$submissions = 0;
Http::globalMiddleware(function (callable $handler) use (&$dropNextResponse, &$submissions) {
    return function (RequestInterface $request, array $options) use ($handler, &$dropNextResponse, &$submissions) {
        if ($request->getUri()->getHost() !== 'ferma-test.ofd.ru' || $request->getUri()->getScheme() !== 'https') {
            throw new RuntimeException('Acceptance requests must use the official Ferma sandbox.');
        }
        $submit = $request->getUri()->getPath() === '/api/kkt/cloud/receipt';
        $submissions += (int) $submit;

        return $handler($request, $options)->then(function (ResponseInterface $response) use ($submit, &$dropNextResponse) {
            if ($submit && $dropNextResponse && $response->getStatusCode() === 200) {
                $dropNextResponse = false;
                throw new \Illuminate\Http\Client\ConnectionException('Simulated loss of the sandbox receipt response.');
            }

            return $response;
        });
    };
});

Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
    if ($event->response->failed() || ($event->response->json('Status') ?? 'Success') !== 'Success') {
        $code = $event->response->json('Error.Code');
        $path = parse_url($event->request->url(), PHP_URL_PATH);
        printf("Sandbox HTTP diagnostic %s: %d, error %s\n", $path, $event->response->status(), is_numeric($code) ? $code : '?');
    }
});

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function issue(FiscalReceipt $receipt): FiscalReceipt
{
    for ($attempt = 0; $attempt < 12 && in_array($receipt->state, ['queued', 'checking'], true); ++$attempt) {
        $receipt->update(['next_check_at' => now()->subSecond()]);
        app()->call([new ProcessFiscalReceipt($receipt->id), 'handle']);
        $receipt->refresh();
        if ($receipt->state === 'checking') {
            usleep(1200000);
        }
    }

    return $receipt;
}

function confirm(FiscalReceipt $receipt, string $scenario): FiscalReceipt
{
    $receipt = issue($receipt);
    printf("%s: %s %s %s %s\n", $scenario, $receipt->state, $receipt->reason ?? '',
        $receipt->operation, $receipt->receipt_url ?? '');
    verify($receipt->state === 'issued' && filled($receipt->receipt_url), "$scenario did not return an electronic receipt.");

    return $receipt;
}

verify($app->environment('testing') && DB::getDatabaseName() === ':memory:', 'Expected the isolated SQLite database.');
verify(Artisan::call('migrate', ['--force' => true]) === 0, 'Could not migrate the isolated database.');
$seed = random_int(10000000, 900000000);
foreach (['orders', 'payments', 'payment_refunds', 'fiscal_receipts'] as $table) {
    DB::table('sqlite_sequence')->updateOrInsert(['name' => $table], ['seq' => $seed]);
}

$ferma = app(Ferma::class);
$cashbox = retry(3, fn () => $ferma->health(), 1000)['Data'][0] ?? [];
verify((int) ($cashbox['deviceId'] ?? 0) === config('fiscalization.device_id'), 'The test cash register was not found.');
printf("Cash register: FFD %s, ID %d, %s\n", $cashbox['ffdVersion'] ?? '?', $cashbox['deviceId'], $cashbox['kktState'] ?? '?');

$method = PaymentMethod::create(['name' => 'Ferma sandbox', 'code' => 'sandbox', 'gateway' => 'sberbank_acquiring']);
$product = Product::factory()->create(['name' => 'Демо-комплект, основной модуль']);
$component = Product::factory()->create(['name' => 'Демо-комплект, дополнительный модуль']);
$fixture = static function (bool $bundle = false) use ($method, $product, $component): array {
    $order = Order::factory()->create([
        'total' => 130, 'delivery_cost' => 20, 'assembly_cost' => 10,
        'contact_email' => getenv('FERMA_DEMO_EMAIL') ?: 'qa@example.com',
        'status' => 'manager_processing',
    ]);
    if ($bundle) {
        $metadata = ['bundle_id' => $product->id, 'primary_sku_id' => $product->id, 'bundle_quantity' => 1];
        $order->update(['bundle_snapshot' => $metadata + ['components' => [
            ['product_id' => $product->id, 'quantity' => 1, 'total' => 70],
            ['product_id' => $component->id, 'quantity' => 1, 'total' => 30],
        ]]]);
        $item = $order->items()->create([
            'product_id' => $product->id, 'quantity' => 1, 'price' => 70, 'total' => 70,
            'pricing_snapshot' => ['bundle' => $metadata],
        ]);
        $order->items()->create([
            'product_id' => $component->id, 'quantity' => 1, 'price' => 30, 'total' => 30,
            'pricing_snapshot' => ['bundle' => $metadata],
        ]);
    } else {
        $item = $order->items()->create([
            'product_id' => $product->id, 'quantity' => 3, 'price' => 40, 'total' => 100,
        ]);
    }
    $payment = $order->payments()->create([
        'payment_method_id' => $method->id, 'currency' => 'RUB', 'amount' => 130, 'status' => 'pending',
    ]);

    return [$order, $payment, 'item-'.$item->id];
};
$refund = static function ($payment, int $amount): FiscalReceipt {
    $refund = PaymentRefund::create([
        'payment_id' => $payment->id, 'refund_id' => 'sandbox-'.bin2hex(random_bytes(6)),
        'amount' => $amount, 'gateway' => 'sberbank_acquiring', 'status' => PaymentRefund::STATUS_PENDING,
    ]);
    $refund->update(['status' => PaymentRefund::STATUS_COMPLETED]);

    return FiscalReceipt::query()->where('operation', 'market-refund-'.$refund->id)->sole();
};

$workflow = app(Fiscalization::class);
if (! in_array('--rejection-only', $argv, true)) {
    [$order, $payment] = $fixture(bundle: true);
    $dropNextResponse = true;
    $payment->update(['status' => 'paid', 'amount_paid' => 130]);
    $full = $order->fiscalReceipts()->sole();
    $before = $submissions;
    $product->update(['price' => 5000]);
    $items = $full->payload['Request']['CustomerReceipt']['Items'];
    verify(array_column($items, 'Amount') === [70, 30, 20, 10], 'The receipt must use the saved prices of the two bundle components and services.');
    confirm($full, 'Full bundle prepayment at frozen prices with lost response');
    verify(! $dropNextResponse && $submissions === $before + 1, 'Expected reconciliation without a second submission.');
    $workflow->payment($payment->fresh());
    verify($order->fiscalReceipts()->count() === 1, 'Repeated payment registration created a new fiscal operation.');
    $workflow->handover($order, 1, 'delivery');
    $workflow->handover($order, 1, 'delivery');
    confirm($order->fiscalReceipts()->where('kind', 'settlement')->sole(), 'Delivery settlement');
    Carbon::setTestNow(now()->addDay());
    try {
        $workflow->handover($order, 1, 'assembly');
    } finally {
        Carbon::setTestNow();
    }
    $dates = DB::table('fiscal_fulfillments')->where('order_id', $order->id)->orderBy('id')->pluck('confirmed_at');
    verify(count($dates) === 2 && substr($dates[0], 0, 10) !== substr($dates[1], 0, 10), 'Delivery and assembly should retain separate dates.');
    confirm($order->fiscalReceipts()->where('kind', 'settlement')->where('amount_minor', 1000)->sole(), 'Assembly settlement');
    confirm($refund($payment, 130), 'Full refund after handover');

    [$order, $payment, $position] = $fixture();
    $payment->update(['status' => 'partially_paid', 'amount_paid' => 50]);
    $first = $workflow->prepare($order->fiscalReceipts()->sole(), [$position => 5000], 1);
    confirm($first, 'Partial prepayment allocated to a product');
    $return = $workflow->prepare($refund($payment, 25), [$position => 2500], 1);
    confirm($return, 'Partial refund before handover');
    $workflow->handover($order, 1, 'delivery');
    confirm($order->fiscalReceipts()->where('kind', 'settlement')->sole(), 'Delivery with outstanding balance');
    $payment->update(['status' => 'paid', 'amount_paid' => 130]);
    $balance = $order->fiscalReceipts()->where('operation', 'market-prepayment-'.$payment->id.'-13000')->sole();
    $balance = $workflow->prepare($balance, [$position => 4166, $position.'-rounding' => 3334, 'delivery' => 500], 1);
    confirm($balance, 'Later payment against the outstanding balance');

    printf("Validated functional sandbox run. Receipt submissions: %d\n", $submissions);
}

[$order, $payment] = $fixture();
$snapshot = app(ReceiptPayload::class)->snapshot($order);
$allocation = array_map(fn (array $line) => $line['total'], $snapshot['lines']);
$operation = 'market-demo-invalid-tax-'.$seed;
$payload = app(ReceiptPayload::class)->build($snapshot, $operation, 'prepayment', $allocation, array_fill_keys(array_keys($allocation), 1));
$payload['Request']['CustomerReceipt']['TaxationSystem'] = 'Unified';
$invalid = FiscalReceipt::query()->create([
    'order_id' => $order->id, 'payment_id' => $payment->id, 'operation' => $operation,
    'provider' => 'ferma', 'kind' => 'prepayment', 'state' => 'queued',
    'amount_minor' => array_sum($allocation), 'payload' => $payload, 'next_check_at' => now(),
]);
$rejected = issue($invalid);
printf("Invalid taxation: %s %s %s\n", $rejected->state, $rejected->reason ?? '', $rejected->operation);
verify($rejected->state === 'review' && $rejected->reason === FermaValidationRejection::REASON, 'Expected a definitive sandbox rejection of invalid taxation.');
$retry = $workflow->recoverRejected($rejected, 1);
verify($retry->operation !== $rejected->operation && $rejected->fresh()->state === 'superseded', 'The failed operation must be retained.');
$confirmed = confirm($retry, 'Reissue after correcting a definitive Ferma rejection');
printf("Verified invoice reconciliation for %s. Total receipt submissions: %d\n", $confirmed->operation, $submissions);
