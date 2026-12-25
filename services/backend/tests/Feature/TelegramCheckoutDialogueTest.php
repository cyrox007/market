<?php
namespace Tests\Feature;

use App\Events\OrderCreated;
use App\Models\CustomerNotificationEvent;
use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\StaffNotificationEvent;
use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Services\Telegram\ReplyDelivery;
use App\Services\Telegram\TelegramCart;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Vanilo\Cart\Models\CartProxy;

final class TelegramCheckoutDialogueTest extends TestCase
{
    private const SECRET = 'synthetic_webhook_secret_never_real_xyz';
    private const CHAT = 456789;
    private const REGION = '1200000000000';
    private const LOCALITY = '1200100100000';
    private const BUILDING = '11111111-2222-4333-8444-555555555555';
    private int $update = 100;
    private int $message = 1000;
    private bool $addressUnavailable = false;
    private string $notificationResult = 'sent';
    private int $notificationCalls = 0;

    protected function setUp(): void
    {
        parent::setUp(); Http::preventStrayRequests(); Queue::fake(); Mail::fake(); Event::fake([OrderCreated::class]);
        config(['telegram.enabled' => true, 'telegram.checkout_enabled' => true, 'telegram.legal_version' => 'synthetic-legal-v1', 'app.frontend_url' => 'https://catalog.example.test',
            'telegram.bots.test' => ['id' => 999123, 'token' => '999123:synthetic_token_not_real_abcdefghijklmnop', 'secret' => self::SECRET],
            'telegram.bots.production' => ['id' => null, 'token' => null, 'secret' => null], 'address_directory.base_url' => 'https://address.example.test']);
    }

    private function fixture(bool $multi = false, bool $seedCart = true): array
    {
        $region = ShippingLocation::factory()->create(['name' => 'Synthetic region', 'sort_order' => 0, 'is_active' => true, 'type' => 'region', 'code' => substr(self::REGION, 0, 2)]);
        $sku = Product::factory()->create(['name' => 'Synthetic chair', 'sku' => 'SYN-CHAIR', 'price' => 1000, 'stock' => 0]);
        $second = Product::factory()->create(['name' => 'Synthetic table', 'sku' => 'SYN-TABLE', 'price' => 1500, 'stock' => 0]);
        $warehouse = Warehouse::create(['name' => 'Synthetic pickup', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true,
            'address' => 'Synthetic pickup address', 'latitude' => 52.6, 'longitude' => 39.6, 'pickup_enabled' => true,
            'address_snapshot' => ['target' => ['kind' => 'building', 'externalId' => self::BUILDING, 'name' => '10'], 'path' => [['kind' => 'region', 'externalId' => self::REGION]], 'label' => 'Synthetic pickup address']]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => 5]);
        $warehouse->productStocks()->create(['product_id' => $second->id, 'quantity' => 5]);
        $reg = ['kind' => 'region', 'externalId' => self::REGION, 'kladrCode' => self::REGION, 'name' => 'Synthetic region'];
        $loc = ['kind' => 'locality', 'externalId' => self::LOCALITY, 'kladrCode' => self::LOCALITY, 'name' => 'Synthetic city', 'label' => 'Synthetic city', 'latitude' => 52.6, 'longitude' => 39.6, 'coordinatePrecision' => 'settlement_centre'];
        $building = ['kind' => 'building','externalId' => self::BUILDING,'name' => '10','label'=>'Synthetic city, Synthetic street, 10','source'=>'gar','latitude'=>52.6,'longitude'=>39.6,'coordinatePrecision'=>'building'];
        Http::fake([
            'https://address.example.test/api/v2/address/hierarchy/'.self::REGION => Http::response(['target' => $reg, 'path' => [], 'label' => 'Synthetic region']),
            'https://address.example.test/api/v2/address/hierarchy/'.self::LOCALITY => Http::response(['target' => $loc, 'path' => [$reg], 'label' => 'Synthetic city']),
            'https://address.example.test/api/v2/address/hierarchy/'.self::BUILDING => Http::response(['target' => $building, 'path' => [$reg,$loc,['kind'=>'street','externalId'=>'12001001000000100','name'=>'Synthetic street']], 'label' => $building['label']]),
            'https://address.example.test/api/v2/address/search*' => fn () => $this->addressUnavailable ? Http::response([], 503) : Http::response(['data' => [$building]]),
            'https://address.example.test/api/v2/address/localities*' => Http::response(['data' => [$loc]]),
            'https://api.telegram.org/*' => function ($request) {
                if (str_ends_with($request->url(), '/sendMessage') && str_contains((string)($request['text']??''), '. Номер заказа: ')) {
                    $this->notificationCalls++;
                    if ($this->notificationResult==='forbidden') return Http::response(['ok'=>false,'error_code'=>403],403);
                    if ($this->notificationResult==='retry') return Http::response(['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>75]],429);
                    if ($this->notificationResult==='unknown') return Http::response(['ok'=>false,'error_code'=>500],500);
                }
                if (str_ends_with($request->url(), '/answerCallbackQuery')) { return Http::response(['ok' => true, 'result' => true]); }
                return Http::response(['ok' => true, 'result' => ['message_id' => str_ends_with($request->url(), '/editMessageText') ? $request['message_id'] : ++$this->message]]);
            },
        ]);
        $profile = $warehouse->deliveryProfiles()->create(['name' => 'Synthetic delivery', 'coverage_type' => 'locations', 'directory_territories' => [['kind' => 'region', 'externalId' => self::REGION]], 'base_price' => 50,
            'service_tariffs' => ['requires_assembly' => true, 'assembly_price' => 30], 'delivery_days_min' => 1, 'delivery_days_max' => 3]);
        $cash = PaymentMethod::where('code','cash')->first() ?? new PaymentMethod(['code'=>'cash']);
        $cash->fill(['name'=>'Synthetic cash','gateway'=>'manual','is_active'=>true,'is_enabled'=>true,'is_coming_soon'=>false])->save();
        if (! $seedCart) { return [$region, $sku, $second, $warehouse, $profile, $cash]; }
        $dialogue = TelegramDialogue::create(['bot_id'=>999123,'profile'=>'test','chat_id'=>self::CHAT,'revision'=>1,'last_update_id'=>1,'stage'=>'catalog','region_id'=>$region->id]);
        DB::transaction(function () use ($dialogue, $sku, $second, $multi): void {
            app(TelegramCart::class)->add($dialogue, $sku->id, '1000.00');
            if ($multi) { app(TelegramCart::class)->add($dialogue, $second->id, '1500.00'); }
        });
        return [$dialogue->fresh(), $sku, $second, $warehouse, $profile, $cash];
    }

    private function command(string $text, int $chat = self::CHAT): void
    {
        $this->postJson('/api/v1/integration/telegram/test/webhook', ['update_id'=>++$this->update,'message'=>['message_id'=>1,'text'=>$text,'from'=>['id'=>$chat,'is_bot'=>false,'username'=>'synthetic_same_public_name'],'chat'=>['id'=>$chat,'type'=>'private']]], ['X-Telegram-Bot-Api-Secret-Token'=>self::SECRET])->assertNoContent();
    }

    private function show(int $chat = self::CHAT): array
    {
        $d = TelegramDialogue::where('chat_id',$chat)->where('bot_id',(int)config('telegram.bots.test.id'))->firstOrFail();
        $reply = TelegramReply::where('dialogue_id',$d->id)->where('revision',$d->revision)->whereIn('method',['send','edit','photo'])->latest('id')->firstOrFail();
        $payload = $reply->parameters;
        app(ReplyDelivery::class)->process($reply->id, app(TelegramTransport::class));
        self::assertSame('sent',$reply->fresh()->state);
        $buttons=[];
        foreach ($payload['keyboard']['inline_keyboard'] ?? [] as $row) { foreach ($row as $button) {
            $cb=TelegramCallback::where('digest',hash('sha256',$button['callback_data']))->firstOrFail();
            self::assertNotNull($cb->message_id); $buttons[$button['text']]=['token'=>$button['callback_data'],'message'=>$cb->message_id,'photo'=>$reply->method==='photo'];
        }}
        return ['text'=>$payload['text'],'buttons'=>$buttons];
    }

    private function button(array $screen,string $contains): array
    {
        foreach ($screen['buttons'] as $label=>$button) { if (str_contains($label,$contains)) return $button; }
        self::fail('Synthetic expected button absent: '.$contains.' / '.$screen['text']);
    }

    private function click(array $button,int $chat=self::CHAT,?int $sameUpdate=null): void
    {
        $message=['message_id'=>$button['message'],'chat'=>['id'=>$chat,'type'=>'private']];
        if($button['photo']) $message['photo']=[['file_id'=>'synthetic']];
        $id=$sameUpdate ?? ++$this->update;
        $this->postJson('/api/v1/integration/telegram/test/webhook',['update_id'=>$id,'callback_query'=>['id'=>'synthetic_'.$id,'data'=>$button['token'],'from'=>['id'=>$chat,'is_bot'=>false],'message'=>$message]],['X-Telegram-Bot-Api-Secret-Token'=>self::SECRET])->assertNoContent();
    }

    private function contact(): array
    {
        $this->command('/checkout'); $screen=$this->show(); self::assertStringContainsString('https://catalog.example.test/privacy',$screen['text']);
        $this->click($this->button($screen,'Согласен')); $this->show(); $this->command('Synthetic Buyer'); $this->show();
        $this->command('bad phone'); self::assertStringContainsString('Некорректный телефон',$this->show()['text']);
        $this->command('+79001234567'); $this->show(); $this->command('not-email'); self::assertStringContainsString('действительный email',$this->show()['text']);
        $this->command('guest@example.test'); return $this->show();
    }

    private function reviewDelivery(): array
    {
        $s=$this->contact(); $this->click($this->button($s,'Доставка')); $this->show();
        $this->command('Synthetic city, Synthetic street, 10'); $s=$this->show(); $this->click($this->button($s,'Synthetic city')); $s=$this->show();
        $this->click($this->button($s,'Пропустить')); return $this->show();
    }

    private function reviewPickup(): array
    {
        $s=$this->contact(); $this->click($this->button($s,'Самовывоз')); $this->show();
        $this->command('Synthetic city'); $s=$this->show(); $this->click($this->button($s,'Synthetic city')); $s=$this->show();
        $this->click($this->button($s,'Synthetic pickup')); return $this->show();
    }

    private function openCatalogCart(Product $sku): TelegramDialogue
    {
        $this->command('/region'); $s=$this->show(); $this->click($this->button($s,'Synthetic region')); $this->show();
        $this->command('/search'); $this->show(); $this->command('SYN-CHAIR'); $s=$this->show();
        $this->click($this->button($s,'Synthetic chair')); $s=$this->show(); self::assertStringContainsString('1 000,00 ₽',$s['text']);
        $this->click($this->button($s,'Добавить')); $s=$this->show(); self::assertStringContainsString('Корзина: 1 шт.',$s['text']);
        $dialogue=TelegramDialogue::where('chat_id',self::CHAT)->sole();
        self::assertSame($sku->id,(int)CartProxy::findOrFail($dialogue->cart_id)->items()->sole()->product_id);
        return $dialogue;
    }

    private function subscribe(): void
    {
        $this->command('/notifications'); $s=$this->show(); $this->click($this->button($s,'Включить Telegram')); $s=$this->show();
        self::assertStringContainsString('отдельное добровольное согласие',$s['text']);
        $this->click($this->button($s,'Подтверждаю подписку')); self::assertStringContainsString('Подписка включена',$this->show()['text']);
    }

    private function notifyStatus(Order $order, \App\Models\Order\OrderStatus $status): \App\Models\CustomerNotificationDelivery
    {
        $order->changeStatus($status);
        $event=CustomerNotificationEvent::where('order_id',$order->id)->latest('id')->firstOrFail();
        return $event->deliveries()->where('channel','telegram')->sole();
    }

    private function processNotice(\App\Models\CustomerNotificationDelivery $delivery): void
    {
        $sender=$this->createMock(\App\Services\CustomerNotifications\CustomerMailSender::class);
        $sender->expects($this->never())->method('prepare'); $sender->expects($this->never())->method('send');
        app(\App\Services\CustomerNotifications\Deliveries::class)->process($delivery->id,$sender);
    }

    public function test_order_history_and_optional_shared_delivery_consent_revocation_and_blocking(): void
    {
        config(['customer_notifications.telegram_enabled'=>true,'customer_notifications.mail.status'=>true]);
        [$dialogue]=$this->fixture(); $review=$this->reviewDelivery(); $this->click($this->button($review,'Подтверждаю')); $this->show();
        $order=Order::where('source','telegram')->sole(); $subject=\App\Models\TelegramOrderSubject::sole();
        self::assertNull($subject->destination); self::assertSame('off',$subject->state);
        self::assertSame(0,\App\Models\CustomerNotificationDelivery::where('channel','telegram')->count());
        $this->command('/orders'); self::assertStringContainsString($order->number,$this->show()['text']);
        $this->command('/orders',456788); self::assertStringNotContainsString($order->number,$this->show(456788)['text']);
        $this->command('guest@example.test',456788); $this->command('/orders',456788); self::assertStringNotContainsString($order->number,$this->show(456788)['text']);
        config(['telegram.bots.test.id'=>999126,'telegram.bots.test.token'=>'999126:synthetic_token_not_real_abcdefghijklmnop']);
        $this->command('/orders'); self::assertStringNotContainsString($order->number,$this->show()['text']);
        config(['telegram.bots.test.id'=>999123,'telegram.bots.test.token'=>'999123:synthetic_token_not_real_abcdefghijklmnop']);
        $this->subscribe(); self::assertSame('active',$subject->fresh()->state);
        self::assertStringNotContainsString((string)self::CHAT,DB::table('telegram_order_subjects')->where('id',$subject->id)->value('destination'));
        DB::transaction(fn()=>app(\App\Services\CustomerNotifications\OrderFacts::class)->created($order));
        self::assertSame(0,\App\Models\CustomerNotificationDelivery::where('channel','telegram')->count());
        $this->travelTo($order->cooling_until->copy()->addSecond());
        $delivery=$this->notifyStatus($order,\App\Models\Order\OrderStatus::ASSEMBLING);
        $event=$delivery->event()->firstOrFail(); $transition=$order->statusHistory()->where('status','assembling')->firstOrFail();
        DB::transaction(fn()=>app(\App\Services\CustomerNotifications\OrderFacts::class)->transition($order,$transition->id,'manager_processing'));
        self::assertSame(1,$event->deliveries()->where('channel','telegram')->count());
        self::assertSame(1,$event->deliveries()->where('channel','mail')->count());
        $this->notificationResult='retry'; $this->processNotice($delivery); self::assertSame('pending',$delivery->fresh()->state);
        $this->processNotice($delivery); self::assertSame(1,$this->notificationCalls);
        $this->travel(76)->seconds(); $this->notificationResult='sent'; $this->processNotice($delivery); $this->processNotice($delivery);
        self::assertSame(2,$this->notificationCalls); self::assertSame('sent',$delivery->fresh()->state);
        $this->command('/orders'); self::assertStringContainsString('Собирается',$this->show()['text']);
        $pending=$this->notifyStatus($order,\App\Models\Order\OrderStatus::ASSEMBLED);
        $this->command('/notifications'); $s=$this->show(); $this->click($this->button($s,'Отключить Telegram')); $this->show();
        self::assertNull($subject->fresh()->destination); $this->subscribe();
        $this->processNotice($pending); self::assertSame('skipped',$pending->fresh()->state); self::assertSame(2,$this->notificationCalls);
        $blocked=$this->notifyStatus($order,\App\Models\Order\OrderStatus::SHIPPED); $this->notificationResult='forbidden'; $this->processNotice($blocked);
        self::assertSame('failed',$blocked->fresh()->state); self::assertSame('blocked',$subject->fresh()->state); self::assertNull($subject->fresh()->destination);
        $order->changeStatus(\App\Models\Order\OrderStatus::IN_TRANSIT);
        self::assertSame(0,CustomerNotificationEvent::where('order_id',$order->id)->latest('id')->firstOrFail()->deliveries()->where('channel','telegram')->count());
        $this->subscribe(); $unknown=$this->notifyStatus($order,\App\Models\Order\OrderStatus::ASSEMBLED);
        $this->notificationResult='unknown'; $this->processNotice($unknown); $this->travel(5)->minutes(); $this->processNotice($unknown);
        self::assertSame('uncertain',$unknown->fresh()->state); self::assertSame(4,$this->notificationCalls);
        $disabled=$this->notifyStatus($order,\App\Models\Order\OrderStatus::SHIPPED); config(['customer_notifications.telegram_enabled'=>false]);
        $this->processNotice($disabled); self::assertSame('skipped',$disabled->fresh()->state); self::assertSame(4,$this->notificationCalls);
        $this->command('/notifications'); $s=$this->show(); $this->click($this->button($s,'Отвязать заказы')); $s=$this->show();
        $this->click($this->button($s,'Подтверждаю отвязку')); $this->show();
        self::assertSame(0,\App\Models\TelegramOrderSubject::count()); self::assertSame(0,DB::table('telegram_order_bindings')->count());
        self::assertNull($dialogue->fresh()->last_order_number); self::assertSame('guest@example.test',$order->fresh()->contact_email);
        $this->command('/orders'); self::assertStringNotContainsString($order->number,$this->show()['text']);
        self::assertSame(1,Order::where('source','telegram')->count()); self::assertSame('pending',$event->deliveries()->where('channel','mail')->sole()->state);
        Mail::assertNothingSent();
    }

    public function test_owned_order_history_survives_dialogue_expiry_but_unlink_guards_rollback(): void
    {
        [$dialogue]=$this->fixture(); $review=$this->reviewPickup(); $this->click($this->button($review,'Подтверждаю')); $this->show();
        $order=Order::where('source','telegram')->sole();
        $migration=require database_path('migrations/2026_12_25_183000_create_telegram_order_channel.php');
        try { $migration->down(); self::fail('Live binding must prevent destructive rollback.'); }
        catch (\RuntimeException $error) { self::assertStringContainsString('bindings',$error->getMessage()); }
        $this->travel(8)->days(); app(ReplyDelivery::class)->prune(); self::assertNull(TelegramDialogue::find($dialogue->id));
        $this->command('/orders'); self::assertStringContainsString($order->number,$this->show()['text']);
        $this->command('/orders',456788); self::assertStringNotContainsString($order->number,$this->show(456788)['text']);
        self::assertNull(\App\Models\TelegramOrderSubject::sole()->destination);
        // Deleting an isolated test order removes the ownership edge; bounded cleanup removes orphan preference.
        DB::table('telegram_order_bindings')->where('order_id',$order->id)->delete();
        app(ReplyDelivery::class)->prune(); self::assertSame(0,\App\Models\TelegramOrderSubject::count());
        self::assertSame(1,Order::where('source','telegram')->count());
    }

    public function test_new_order_after_consent_uses_one_optional_created_delivery_and_own_multiple_orders(): void
    {
        config(['customer_notifications.telegram_enabled'=>true,'customer_notifications.mail.created'=>true]);
        [$dialogue,$sku]=$this->fixture(); $review=$this->reviewPickup(); $this->click($this->button($review,'Подтверждаю')); $this->show();
        $first=Order::where('source','telegram')->sole(); $this->subscribe();
        $this->openCatalogCart($sku); $review=$this->reviewPickup(); $this->click($this->button($review,'Подтверждаю')); $this->show();
        $second=Order::where('source','telegram')->where('id','!=',$first->id)->sole();
        $web=Order::factory()->create(['contact_email'=>'guest@example.test']);
        $this->command('/cart'); $s=$this->show(); $this->click($this->button($s,'Мои заказы')); $history=$this->show()['text'];
        self::assertStringContainsString($first->number,$history); self::assertStringContainsString($second->number,$history); self::assertStringNotContainsString($web->number,$history);
        $created=CustomerNotificationEvent::where('order_id',$second->id)->where('type','order.created')->sole();
        $delivery=$created->deliveries()->where('channel','telegram')->sole(); self::assertSame(1,$created->deliveries()->where('channel','mail')->count());
        self::assertSame(2,DB::table('telegram_order_bindings')->count()); self::assertSame(1,\App\Models\TelegramOrderSubject::count());
        $rows=app(\App\Services\StaffNotifications\StaffNotificationDiagnostics::class)->customerDeliveries('all')->items();
        $telegram=collect($rows)->firstWhere('id',$delivery->id); self::assertFalse($telegram['mandatory']);
        $mail=collect($rows)->firstWhere('id',$created->deliveries()->where('channel','mail')->sole()->id); self::assertTrue($mail['mandatory']);
        $this->processNotice($delivery); self::assertSame('sent',$delivery->fresh()->state); self::assertSame(1,$this->notificationCalls); Mail::assertNothingSent();
    }

    public function test_pilot_catalogue_to_order_outage_resume_stop_and_metrics(): void
    {
        [$region,$sku,$second,$warehouse]=$this->fixture(false, false);
        $dialogue=$this->openCatalogCart($sku);
        $s=$this->contact(); $this->click($this->button($s,'Доставка')); $this->show();
        $raw=DB::table('telegram_dialogues')->where('id',$dialogue->id)->value('checkout_context');
        self::assertStringNotContainsString('guest@example.test',$raw); self::assertStringNotContainsString('79001234567',$raw);
        $this->addressUnavailable=true; $this->command('Synthetic city, Synthetic street, 10');
        self::assertStringContainsString('Справочник временно недоступен',$this->show()['text']); self::assertSame(0,Order::where('source','telegram')->count());
        $this->addressUnavailable=false; $this->command('/resume'); $this->show();
        $this->command('Synthetic city, Synthetic street, 10'); $s=$this->show(); $this->click($this->button($s,'Synthetic city')); $s=$this->show();
        $this->click($this->button($s,'Пропустить')); $review=$this->show(); self::assertStringContainsString('1 080,00 ₽',$review['text']);
        $this->artisan('telegram:status')->expectsOutput('new_orders_gate: open')->expectsOutput('orders_created_24h: 0')->expectsOutput('active_checkout_drafts: 1')->assertSuccessful();
        config(['telegram.checkout_enabled'=>false]); $this->click($this->button($review,'Подтверждаю'));
        self::assertStringContainsString('недоступно',$this->show()['text']); self::assertNull($dialogue->fresh()->checkout_context);
        self::assertSame(0,Order::where('source','telegram')->count()); self::assertSame(1,CartProxy::findOrFail($dialogue->cart_id)->items()->count());
        $this->artisan('telegram:status')->expectsOutput('new_orders_gate: closed')->expectsOutput('orders_created_24h: 0')->expectsOutput('active_checkout_drafts: 0')->assertSuccessful();
        config(['telegram.checkout_enabled'=>true]); $review=$this->reviewDelivery(); $this->click($this->button($review,'Подтверждаю')); $this->show();
        $order=Order::where('source','telegram')->sole(); self::assertEquals(1080,$order->total);
        config(['telegram.checkout_enabled'=>false]); $this->command('/checkout'); self::assertStringContainsString($order->number,$this->show()['text']);
        $this->command('/checkout',456788); self::assertStringNotContainsString($order->number,$this->show(456788)['text']);
        self::assertSame(1,Order::where('source','telegram')->count()); $this->assertDatabaseCount('payments',0); Mail::assertNothingSent();
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call('telegram:status'));
        $output=\Illuminate\Support\Facades\Artisan::output();
        self::assertStringContainsString('new_orders_gate: closed',$output); self::assertStringContainsString('orders_created_24h: 1',$output);
        foreach ([$order->number,'guest@example.test','79001234567',self::SECRET,(string)self::CHAT] as $private) { self::assertStringNotContainsString($private,$output); }
        \Spatie\Permission\Models\Role::findOrCreate('manager', 'web');
        $manager=\App\Models\User::factory()->create(); $manager->assignRole('manager');
        foreach (['viewAny orders','view orders','update orders'] as $permission) { $manager->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission,'web')); }
        $this->actingAs($manager); \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin_sv'));
        \Livewire\Livewire::test(\App\Filament\Resources\Orders\Pages\EditOrder::class,['record'=>$order->id])->assertSuccessful()->assertSee('Источник заказа')->assertSee('Telegram')->assertSee($order->number)->assertFormFieldDoesNotExist('source');
    }

    public function test_delivery_multi_sku_quantity_and_shared_order_replay(): void
    {
        [$dialogue,$sku,$second,$warehouse]=$this->fixture(true); $before=Order::count();
        $this->command('/cart'); $s=$this->show(); $this->click($this->button($s,'Изменить количество')); $s=$this->show();
        $this->click($this->button($s,'Synthetic chair')); $this->show(); $this->command('2'); self::assertStringContainsString('3 шт.',$this->show()['text']);
        $review=$this->reviewDelivery(); self::assertStringContainsString('3 580,00 ₽',$review['text']); self::assertStringContainsString('g…@example.test',$review['text']);
        self::assertSame($before,Order::count()); $confirm=$this->button($review,'Подтверждаю');
        $this->click($confirm); $success=$this->show(); self::assertStringContainsString('Заказ создан: ORD',$success['text']);
        $order=Order::query()->where('source','telegram')->sole();
        self::assertSame('telegram',$order->source); self::assertTrue($order->guest_checkout); self::assertNull($order->user_id); self::assertNull($order->guest_token_hash);
        self::assertSame('guest@example.test',$order->contact_email); self::assertSame('cash',$order->payment_method);
        self::assertEquals(3500,$order->subtotal); self::assertEquals(50,$order->delivery_cost); self::assertEquals(30,$order->assembly_cost); self::assertEquals(3580,$order->total);
        self::assertSame(2,$order->items()->count()); self::assertSame(2,(int)$order->items()->where('product_id',$sku->id)->sole()->quantity);
        self::assertSame('synthetic-legal-v1',$order->checkout_snapshot['consents']['version']); self::assertTrue($order->checkout_snapshot['consents']['offer']); self::assertTrue($order->checkout_snapshot['consents']['personal_data']);
        self::assertSame(1,$order->statusHistory()->count()); self::assertSame(1,CustomerNotificationEvent::where('order_id',$order->id)->count()); self::assertSame(1,StaffNotificationEvent::where('event_key','order.created:'.$order->id)->count());
        self::assertSame(0,CartProxy::findOrFail($dialogue->cart_id)->items()->count()); self::assertSame(0,DB::table('cart_stock_reservations')->where('owner_hash',$dialogue->reservation_owner)->count());
        self::assertEquals(2,$warehouse->productStocks()->where('product_id',$sku->id)->sole()->reserved_quantity);
        self::assertNull($dialogue->fresh()->checkout_context); self::assertSame($order->number,$dialogue->fresh()->last_order_number);
        $this->click($confirm,self::CHAT,$this->update); $this->click($confirm); $this->click($confirm,456788);
        self::assertSame($before+1,Order::count()); $this->command('/checkout'); self::assertStringContainsString($order->number,$this->show()['text']);
        $this->assertDatabaseCount('payments',0); Mail::assertNothingSent();
        \Spatie\Permission\Models\Role::findOrCreate('manager', 'web');
        $manager = \App\Models\User::factory()->create(); $manager->assignRole('manager');
        foreach (['viewAny orders', 'view orders', 'update orders'] as $permission) { $manager->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web')); }
        $this->actingAs($manager); \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin_sv'));
        \Livewire\Livewire::test(\App\Filament\Resources\Orders\Pages\EditOrder::class, ['record' => $order->id])->assertSuccessful()
            ->assertSee('Источник заказа')->assertSee('Telegram')->assertSee($order->number)->assertFormFieldDoesNotExist('source');
        $this->assertDatabaseCount('payments', 0);
        $matchingAccount = \App\Models\User::factory()->create(['email' => 'guest@example.test']);
        $this->actingAs($matchingAccount, 'sanctum')->getJson('/api/v1/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($matchingAccount, 'sanctum')->getJson('/api/v1/orders/'.$order->id)->assertForbidden();
        $this->actingAs($matchingAccount, 'sanctum')->getJson('/api/v1/orders/'.$order->id.'/payment-config')->assertForbidden();
        $this->actingAs($matchingAccount, 'sanctum')->postJson('/api/v1/orders/'.$order->id.'/cancel')->assertForbidden();
        $this->actingAs($matchingAccount, 'sanctum')->postJson('/api/v1/orders/'.$order->id.'/repeat')->assertForbidden();
        self::assertNull($order->fresh()->user_id);
    }

    public function test_pickup_changed_price_cash_and_stock_require_new_confirmation(): void
    {
        [$region,$sku,$second,$warehouse,$profile,$cash]=$this->fixture(false, false); $before=Order::count();
        $dialogue=$this->openCatalogCart($sku); $review=$this->reviewPickup(); self::assertStringContainsString('1 000,00 ₽',$review['text']);
        $sku->update(['price'=>1200]); $this->click($this->button($review,'Подтверждаю')); $changed=$this->show();
        self::assertStringContainsString('Условия изменились',$changed['text']); self::assertStringContainsString('1 200,00 ₽',$changed['text']); self::assertSame($before,Order::count());
        $cash->update(['is_active'=>false]); $this->click($this->button($changed,'Подтверждаю')); $blocked=$this->show(); self::assertSame($before,Order::count());
        $cash->update(['is_active'=>true]); $this->click($this->button($blocked,'Пересчитать')); $again=$this->show();
        $stock=$warehouse->productStocks()->where('product_id',$sku->id)->sole(); $stock->update(['quantity'=>0]);
        $this->click($this->button($again,'Подтверждаю')); $unavailable=$this->show(); self::assertSame($before,Order::count());
        $stock->update(['quantity'=>5]); $this->click($this->button($unavailable,'Пересчитать')); $fresh=$this->show(); $this->click($this->button($fresh,'Подтверждаю')); $this->show();
        $order=Order::where('source','telegram')->sole(); self::assertSame('pickup',$order->delivery_type); self::assertEquals(1200,$order->total); self::assertEquals(0,$order->delivery_cost); self::assertSame($before+1,Order::count());
        Mail::assertNothingSent();
    }

    public function test_same_total_fulfillment_change_requires_new_confirmation(): void
    {
        [$dialogue,$sku,$second,$warehouse,$profile]=$this->fixture(); $before=Order::count();
        $review=$this->reviewDelivery(); self::assertStringContainsString('1 080,00 ₽',$review['text']);
        $profile->update(['base_price'=>70,'service_tariffs'=>['requires_assembly'=>true,'assembly_price'=>10]]);
        $this->click($this->button($review,'Подтверждаю')); $changed=$this->show();
        self::assertStringContainsString('Условия изменились',$changed['text']); self::assertStringContainsString('1 080,00 ₽',$changed['text']);
        self::assertStringContainsString('Доставка: 70,00 ₽',$changed['text']); self::assertStringContainsString('Сборка: 10,00 ₽',$changed['text']);
        self::assertSame($before,Order::count()); $this->click($this->button($changed,'Подтверждаю')); $this->show();
        $order=Order::where('source','telegram')->sole(); self::assertEquals(1080,$order->total); self::assertEquals(70,$order->delivery_cost); self::assertEquals(10,$order->assembly_cost);
    }

    public function test_split_cart_without_single_warehouse_and_unavailable_cash_are_fail_closed(): void
    {
        [$dialogue,$sku,$second,$warehouse,$profile,$cash]=$this->fixture(true);
        $cash->update(['is_active'=>false]); $this->command('/checkout'); self::assertStringContainsString('оплата наличными недоступна',$this->show()['text']);
        self::assertNull($dialogue->fresh()->checkout_context); $cash->update(['is_active'=>true]);
        $other=Warehouse::create(['name'=>'Synthetic second warehouse','source_type'=>'physical','stock_mode'=>'quantity','is_active'=>true]);
        $other->deliveryProfiles()->create(['name'=>'Synthetic delivery','coverage_type'=>'locations','directory_territories'=>[['kind'=>'region','externalId'=>self::REGION]],'base_price'=>50,'service_tariffs'=>[]]);
        $warehouse->productStocks()->where('product_id',$second->id)->update(['quantity'=>0]);
        $other->productStocks()->create(['product_id'=>$second->id,'quantity'=>5]);
        $screen=$this->reviewDelivery(); self::assertStringContainsString('недоступны',$screen['text']);
        self::assertArrayNotHasKey('Подтверждаю заказ',$screen['buttons']); self::assertSame(0,Order::where('source','telegram')->count());
        self::assertSame(2,CartProxy::findOrFail($dialogue->cart_id)->items()->count());
    }

    public function test_region_mismatch_and_cancel_cannot_create_order_or_retain_draft(): void
    {
        [$dialogue]=$this->fixture();
        $other=ShippingLocation::factory()->create(['type'=>'region','is_active'=>true,'code'=>'13']);
        $dialogue->update(['region_id'=>$other->id]);
        $s=$this->contact(); $this->click($this->button($s,'Доставка')); $this->show();
        $this->command('Synthetic city, Synthetic street, 10'); $s=$this->show(); $this->click($this->button($s,'Synthetic city'));
        self::assertStringContainsString('не соответствует региону',$this->show()['text']); self::assertSame(0,Order::where('source','telegram')->count());
        $this->command('/cancel'); $this->show(); self::assertNull($dialogue->fresh()->checkout_context);
        self::assertSame(1,CartProxy::findOrFail($dialogue->cart_id)->items()->count());
    }

    public function test_legal_gate_version_change_and_expired_contact_context_are_fail_closed(): void
    {
        [$dialogue]=$this->fixture(); config(['telegram.legal_version'=>null]);
        $this->command('/checkout'); self::assertStringContainsString('недоступно',$this->show()['text']); self::assertNull($dialogue->fresh()->checkout_context);
        config(['telegram.legal_version'=>'synthetic-legal-v1']); $this->command('/checkout'); $s=$this->show();
        $this->click($this->button($s,'Согласен')); $this->show(); $this->command('Synthetic Buyer'); $this->show();
        config(['telegram.legal_version'=>'synthetic-legal-v2']); $this->command('+79001234567'); $renew=$this->show();
        self::assertStringContainsString('ознакомьтесь',$renew['text']); self::assertArrayNotHasKey('contact',$dialogue->fresh()->checkout_context);
        $this->click($this->button($renew,'Согласен')); $this->show(); $this->command('Synthetic Buyer'); $this->show();
        $this->travel(31)->minutes(); app(ReplyDelivery::class)->prune(); self::assertNull($dialogue->fresh()->checkout_context);
        self::assertSame(0,Order::where('source','telegram')->count()); Mail::assertNothingSent();
    }
}
