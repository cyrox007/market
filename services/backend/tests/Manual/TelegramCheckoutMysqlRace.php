<?php

use App\Events\OrderCreated;
use App\Jobs\ProcessStaffNotificationEvent;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Services\Telegram\BotProfile;
use App\Services\Telegram\DialogueProcessor;
use App\Services\Telegram\IncomingUpdate;
use App\Services\Telegram\TelegramCart;
use App\Services\Telegram\TelegramCheckoutQuote;
use App\Services\Telegram\TelegramLegalTerms;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Vanilo\Cart\Models\CartProxy;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never { fwrite(STDERR, 'TELEGRAM_CHECKOUT_RACE_FAIL '.$e::class.' '.$e->getLine().PHP_EOL); exit(1); });
if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
    || DB::connection()->getDatabaseName() !== 'activity_audit_ci' || (string) config('database.connections.mysql.host') !== '127.0.0.1') { throw new RuntimeException('Isolated MySQL CI only.'); }
Http::preventStrayRequests(); Queue::fake(); Mail::fake(); Event::fake([OrderCreated::class]);
const REGION_ID = '1200000000000'; const LOCALITY_ID = '1200100100000'; const BUILDING_ID = '11111111-2222-4333-8444-555555555555';
config(['telegram.enabled'=>true,'telegram.checkout_enabled'=>true,'telegram.legal_version'=>'synthetic-legal-v1','app.frontend_url'=>'https://catalog.example.test','address_directory.base_url'=>'https://address.example.test',
    'telegram.bots.test' => ['id'=>999125,'token'=>'999125:synthetic_token_not_real_abcdefghijklmnop','secret'=>'synthetic_webhook_secret_never_real_xyz'], 'telegram.bots.production'=>['id'=>null,'token'=>null,'secret'=>null]]);
$reg = ['kind'=>'region','externalId'=>REGION_ID,'kladrCode'=>REGION_ID,'name'=>'Synthetic region'];
$loc = ['kind'=>'locality','externalId'=>LOCALITY_ID,'kladrCode'=>LOCALITY_ID,'name'=>'Synthetic city','latitude'=>52.6,'longitude'=>39.6];
$building = ['kind'=>'building','externalId'=>BUILDING_ID,'source'=>'gar','name'=>'10','latitude'=>52.6,'longitude'=>39.6,'coordinatePrecision'=>'building'];
Http::fake([
    'https://address.example.test/api/v2/address/hierarchy/'.REGION_ID => Http::response(['target'=>$reg,'path'=>[],'label'=>'Synthetic region']),
    'https://address.example.test/api/v2/address/hierarchy/'.BUILDING_ID => Http::response(['target'=>$building,'path'=>[$reg,$loc,['kind'=>'street','externalId'=>'12001001000000100','name'=>'Synthetic street']],'label'=>'Synthetic city, Synthetic street, 10']),
]);
function check(bool $ok, string $test): void { if (!$ok) throw new RuntimeException($test); echo 'PASS '.$test.PHP_EOL; }
function awaitFiles(array $files): void {
    $deadline = microtime(true) + 10;
    do { clearstatcache(); if (count(array_filter($files, 'is_file')) === count($files)) return; usleep(10000); } while (microtime(true) < $deadline);
    throw new RuntimeException('Barrier timeout.');
}
if (isset($argv[1])) {
    [, $chat, $update, $barrier, $index] = $argv;
    $token = file_get_contents($barrier.'.token');
    touch($barrier.'.'.$index.'.ready'); awaitFiles([$barrier.'.go']);
    app(DialogueProcessor::class)->receive(BotProfile::fromConfig('test'), new IncomingUpdate((int)$update, (int)$chat, null, 'synthetic_'.$update, $token, 7));
    Mail::assertNothingSent();
    file_put_contents($barrier.'.'.$index.'.events', Event::dispatched(OrderCreated::class)->count().':'.Queue::pushed(ProcessStaffNotificationEvent::class)->count());
    exit(0);
}
function race(int $chat, string $token): array {
    $barrier = tempnam(sys_get_temp_dir(), 'telegram-checkout-race-'); $workers = [];
    try {
        file_put_contents($barrier.'.token', $token); chmod($barrier.'.token', 0600);
        foreach ([0,1] as $i) { $p = new Process([PHP_BINARY, __FILE__, (string)$chat, (string)(1001+$i), $barrier, (string)$i]); $p->setTimeout(25)->start(); $workers[] = $p; }
        awaitFiles([$barrier.'.0.ready', $barrier.'.1.ready']); touch($barrier.'.go');
        foreach ($workers as $p) { $p->wait(); if (!$p->isSuccessful()) throw new RuntimeException('Synthetic worker failed.'); }
        $counts = [0,0];
        foreach ([0,1] as $i) { $row = explode(':', file_get_contents($barrier.'.'.$i.'.events')); $counts[0] += (int)$row[0]; $counts[1] += (int)$row[1]; }
        return $counts;
    } finally { foreach ($workers as $p) { if ($p->isRunning()) $p->stop(); } foreach (glob($barrier.'*') as $file) unlink($file); }
}
$before = Order::count(); $payments = DB::table('payments')->count();
$region = ShippingLocation::factory()->create(['type'=>'region','is_active'=>true,'code'=>substr(REGION_ID, 0, 2)]);
$warehouse = Warehouse::create(['name'=>'Synthetic checkout warehouse','source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true]);
$warehouse->deliveryProfiles()->create(['name'=>'Synthetic delivery','coverage_type'=>'locations','directory_territories'=>[['kind'=>'region','externalId'=>REGION_ID]],'base_price'=>50,'service_tariffs'=>[],'delivery_days_min'=>1,'delivery_days_max'=>3]);
$sku = Product::factory()->create(['name'=>'Synthetic checkout SKU','price'=>1000,'stock'=>0]);
$warehouse->productStocks()->create(['product_id'=>$sku->id,'quantity'=>2]);
$cash = PaymentMethod::where('code','cash')->first() ?? new PaymentMethod(['code'=>'cash']);
$cash->fill(['name'=>'Synthetic cash','gateway'=>'manual','is_active'=>true,'is_enabled'=>true,'is_coming_soon'=>false])->save();
$dialogue = TelegramDialogue::create(['bot_id'=>999125,'profile'=>'test','chat_id'=>100125,'region_id'=>$region->id,'revision'=>1,'last_update_id'=>1,'stage'=>'checkout_review']);
DB::transaction(function () use ($dialogue,$sku): void {
    app(TelegramCart::class)->add($dialogue,$sku->id,'1000.00');
    $quote = app(TelegramCheckoutQuote::class)->quote($dialogue,['delivery_type'=>'delivery','directory_external_id'=>BUILDING_ID]);
    $dialogue->checkout_context = ['terms'=>app(TelegramLegalTerms::class)->current(),'consented_at'=>now()->toISOString(),'contact'=>['contact_name'=>'Synthetic Buyer','contact_phone'=>'+79001234567','contact_email'=>'guest@example.test'],
        'step'=>'checkout_review','selection'=>$quote['selection'],'quote'=>$quote,'key'=>bin2hex(random_bytes(24)),'quote_expires_at'=>now()->addMinutes(10)->toISOString()];
    $dialogue->checkout_expires_at = now()->addMinutes(30); $dialogue->save();
});
$token = bin2hex(random_bytes(16));
TelegramCallback::create(['dialogue_id'=>$dialogue->id,'digest'=>hash('sha256',$token),'revision'=>1,'message_id'=>7,'action'=>'co_confirm','arguments'=>[],'expires_at'=>now()->addMinutes(15)]);
$events = race(100125,$token);
$dialogue->refresh(); $order = Order::where('source','telegram')->sole();
check(Order::count() === $before + 1 && $dialogue->last_order_number === $order->number && $dialogue->checkout_context === null, 'two independent confirms one ordinary order and cleared draft');
check($events === [1,1], 'one after-commit ordinary order event and one queued staff fact');
check(DB::table('checkout_attempts')->where('order_id',$order->id)->count() === 1, 'one checkout idempotency attempt');
check($order->items()->count() === 1 && (int)$order->items()->sole()->quantity === 1 && (float)$order->total === 1050.0, 'exact goods and delivery snapshot');
check(DB::table('customer_notification_events')->where('order_id',$order->id)->where('type','order.created')->count() === 1 && DB::table('staff_notification_events')->where('event_key','order.created:'.$order->id)->count() === 1, 'ordinary customer and staff facts exactly once');
check(CartProxy::findOrFail($dialogue->cart_id)->items()->count() === 0 && DB::table('cart_stock_reservations')->where('owner_hash',$dialogue->reservation_owner)->count() === 0 && (int)$warehouse->productStocks()->where('product_id',$sku->id)->sole()->reserved_quantity === 1, 'cart reservation converted to one order reservation');
check(DB::table('payments')->count() === $payments && $order->guest_token_hash === null && $order->user_id === null, 'no payment record or guest capability or account linking');
echo 'TELEGRAM_CHECKOUT_MYSQL_RACE_PASS'.PHP_EOL;
