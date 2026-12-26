<?php
namespace Tests\Feature;

use App\Models\Inventory\Warehouse;
use App\Models\Order\Order;
use App\Models\Pricing\PricingRule;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Services\Telegram\ReplyDelivery;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Vanilo\Cart\Models\CartProxy;

final class TelegramCatalogDialogueTest extends TestCase
{
    private const SECRET = 'synthetic_webhook_secret_never_real_xyz';
    private const CHAT = 456789;
    private int $update = 0;
    private int $message = 100;
    private bool $rejectPhoto = false;

    protected function setUp(): void
    {
        parent::setUp(); Http::preventStrayRequests(); Queue::fake();
        config(['telegram.enabled' => true, 'telegram.bots.test' => ['id' => 999123, 'token' => '999123:synthetic_token_not_real_abcdefghijklmnop', 'secret' => self::SECRET],
            'telegram.bots.production' => ['id' => null, 'token' => null, 'secret' => null], 'telegram.public_media_origin' => 'https://catalog.example.test', 'filesystems.disks.public.url' => 'https://catalog.example.test/storage']);
        Storage::fake('public', ['url' => 'https://catalog.example.test/storage', 'visibility' => 'public']);
    }

    private function fixture(int $quantity = 3): array
    {
        $region = ShippingLocation::factory()->create(['name' => 'Synthetic region', 'sort_order' => 0, 'is_active' => true, 'type' => 'region', 'code' => '12345']);
        $category = Category::factory()->create(['name' => 'Synthetic category', 'priority' => 0]);
        $root = Product::factory()->create(['name' => 'Synthetic root', 'is_variable' => true]); $root->taxons()->attach($category);
        $sku = Product::factory()->create(['name' => 'Synthetic chair', 'sku' => 'SYN-CHAIR', 'parent_product_id' => $root->id, 'price' => 1000, 'stock' => 0, 'length' => 10, 'width' => 20, 'height' => 30]);
        Product::factory()->create(['name' => 'Synthetic hidden', 'sku' => 'SYN-HIDDEN', 'parent_product_id' => $root->id, 'state' => 'draft']);
        $sibling = Product::factory()->create(['name' => 'Synthetic sibling', 'sku' => 'SYN-SIBLING', 'parent_product_id' => $root->id, 'price' => 1100, 'stock' => 0]);
        $warehouse = Warehouse::create(['name' => 'Synthetic stock', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => $quantity]);
        config(['address_directory.base_url' => 'https://address.example.test']);
        Http::fake(['https://address.example.test/api/v2/address/hierarchy/12345' => Http::response(['target' => ['kind' => 'region', 'externalId' => '12345', 'name' => 'Synthetic region', 'kladrCode' => '12345'], 'path' => [], 'label' => 'Synthetic region'])]);
        $warehouse->deliveryProfiles()->create(['name' => 'Synthetic area', 'coverage_type' => 'locations', 'directory_territories' => [['kind' => 'region', 'externalId' => '12345']], 'base_price' => 50, 'service_tariffs' => [], 'delivery_days_min' => 1, 'delivery_days_max' => 3]);
        $rule = PricingRule::create(['name' => 'Synthetic guest rule', 'is_active' => true, 'target_type' => 'products', 'product_ids' => [$sku->id], 'adjustment_type' => 'fixed_price', 'priority' => 10, 'audience_type' => 'guests', 'location_ids' => [$region->id], 'amount' => 800]);
        $link = PrivatePriceLink::create(['name' => 'Synthetic private', 'product_id' => $sku->id, 'price' => 321, 'expires_at' => now()->addDay()]); $link->rotateToken();
        $media = $root->media()->create(['collection_name' => 'images', 'name' => 'Synthetic photo', 'file_name' => 'fixture.png', 'mime_type' => 'image/png', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 5, 'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => []]);
        Storage::disk('public')->put($media->id.'/fixture.png', 'dummy');
        // Every Bot API invocation is intercepted; no real media or Telegram fetch.
        Http::fake(['https://api.telegram.org/*' => function ($request) {
            if ($this->rejectPhoto && str_ends_with($request->url(), '/sendPhoto')) { return Http::response(['ok' => false, 'error_code' => 400], 400); }
            if (str_ends_with($request->url(), '/answerCallbackQuery')) { return Http::response(['ok' => true, 'result' => true]); }
            $id = str_ends_with($request->url(), '/editMessageText') ? $request['message_id'] : ++$this->message;
            return Http::response(['ok' => true, 'result' => ['message_id' => $id]]);
        }]);
        return [$region, $sku, $sibling, $rule, $link, $media];
    }

    private function command(string $text, int $chat = self::CHAT): void
    {
        $this->postJson('/api/v1/integration/telegram/test/webhook', ['update_id' => ++$this->update, 'message' => ['message_id' => 1, 'text' => $text, 'from' => ['id' => $chat, 'is_bot' => false], 'chat' => ['id' => $chat, 'type' => 'private']]], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertNoContent();
    }

    private function show(int $chat = self::CHAT): array
    {
        $d = TelegramDialogue::where('chat_id', $chat)->firstOrFail();
        $reply = TelegramReply::where('dialogue_id', $d->id)->where('revision', $d->revision)->whereIn('method', ['send', 'edit', 'photo'])->latest('id')->firstOrFail();
        $payload = $reply->parameters;
        app(ReplyDelivery::class)->process($reply->id, app(TelegramTransport::class));
        $this->assertSame('sent', $reply->fresh()->state);
        $buttons = [];
        foreach ($payload['keyboard']['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                $callback = TelegramCallback::where('digest', hash('sha256', $button['callback_data']))->firstOrFail();
                $this->assertNotNull($callback->message_id);
                $buttons[$button['text']] = ['token' => $button['callback_data'], 'message' => $callback->message_id, 'photo' => $reply->method === 'photo'];
            }
        }
        return ['text' => $payload['text'], 'photo' => $payload['photo'] ?? null, 'buttons' => $buttons];
    }

    private function click(array $button, int $chat = self::CHAT, ?int $sameUpdate = null): void
    {
        $message = ['message_id' => $button['message'], 'chat' => ['id' => $chat, 'type' => 'private']];
        if ($button['photo']) { $message['photo'] = [['file_id' => 'synthetic']]; }
        $updateId = $sameUpdate ?? ++$this->update;
        $this->postJson('/api/v1/integration/telegram/test/webhook', ['update_id' => $updateId, 'callback_query' => ['id' => 'synthetic_'.$updateId, 'data' => $button['token'], 'from' => ['id' => $chat, 'is_bot' => false], 'message' => $message]], ['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])->assertNoContent();
    }

    private function findButton(array $screen, string $contains): array
    {
        foreach ($screen['buttons'] as $label => $button) { if (str_contains($label, $contains)) { return $button; } }
        self::fail('Expected synthetic button missing: '.$contains);
    }

    private function findCard(int $chat = self::CHAT): array
    {
        $this->command('/region', $chat); $region = $this->show($chat); $this->click($this->findButton($region, 'Synthetic region'), $chat); $this->show($chat);
        $this->command('/search', $chat); $this->show($chat); $this->command('SYN-CHAIR', $chat);
        $products = $this->show($chat); $this->click($this->findButton($products, 'Synthetic chair'), $chat);
        return $this->show($chat);
    }

    public function test_actual_webhook_catalog_photo_variant_guest_cart_and_duplicate_are_isolated(): void
    {
        [$region, $sku, $sibling, $rule, $link, $media] = $this->fixture();
        $orders = Order::count(); $webCart = CartProxy::create(['user_id' => null]);
        $card = $this->findCard();
        $this->assertStringContainsString('800,00 ₽', $card['text']);
        $this->assertStringNotContainsString('321,00', $card['text']);
        $this->assertSame($media->getUrl(), $card['photo']);
        $this->assertStringContainsString('10 x 20 x 30', $card['text']);
        $this->click($this->findButton($card, 'Варианты')); $variants = $this->show();
        $this->assertArrayNotHasKey('Synthetic hidden', $variants['buttons']);
        $this->click($this->findButton($variants, 'Synthetic sibling')); $unavailable = $this->show();
        $this->assertArrayNotHasKey('Добавить 1 шт.', $unavailable['buttons']);
        $card = $this->findCard(); $add = $this->findButton($card, 'Добавить');
        $this->click($add); $added = $this->show();
        $this->assertStringContainsString('Добавлено 1 шт.', $added['text']);
        $this->assertStringContainsString('800,00 ₽', $added['text']);
        $this->click($add, self::CHAT, $this->update); $this->click($add);
        $d = TelegramDialogue::where('chat_id', self::CHAT)->firstOrFail();
        $cart = CartProxy::findOrFail($d->cart_id);
        $this->assertNotSame($webCart->id, $cart->id); $this->assertNull($cart->user_id);
        $this->assertSame(1, (int) $cart->items()->sole()->quantity);
        $this->assertSame($sku->id, (int) $cart->items()->sole()->product_id);
        $this->assertNull($cart->items()->sole()->configuration['private_offer_hash']);
        $this->assertSame(1, (int) DB::table('cart_stock_reservations')->where('owner_hash', $d->reservation_owner)->sum('quantity'));
        $this->assertSame(0, $webCart->items()->count()); $this->assertSame($orders, Order::count());
        $this->assertNotNull($d->reservation_owner);
        $migration = require database_path('migrations/2026_12_25_181000_extend_telegram_catalog_context.php');
        try { $migration->down(); self::fail('Linked cart must prevent destructive rollback.'); }
        catch (\RuntimeException $error) { $this->assertStringContainsString('Telegram carts exist', $error->getMessage()); }
        $this->assertSame(1, (int) $cart->items()->sole()->quantity);
    }

    public function test_category_pagination_and_definitively_rejected_photo_keeps_text_card(): void
    {
        [$region, $sku] = $this->fixture();
        $category = Category::where('name', 'Synthetic category')->firstOrFail();
        foreach (range(1,6) as $i) { $p = Product::factory()->create(['name' => 'Synthetic item '.$i]); $p->taxons()->attach($category); }
        $this->command('/catalog'); $categories = $this->show();
        $this->click($this->findButton($categories, 'Synthetic category')); $first = $this->show();
        $this->assertStringContainsString('Товары · 1', $first['text']);
        $next = $this->findButton($first, 'Далее'); $this->click($next); $second = $this->show();
        $this->assertStringContainsString('Товары · 2', $second['text']);
        $this->click($next); // old revision cannot change the visible page.
        $this->assertSame(2, TelegramDialogue::where('chat_id', self::CHAT)->first()->context['page']);
        $this->command('/search'); $this->show(); $this->command('SYN-CHAIR'); $products = $this->show();
        $this->click($this->findButton($products, 'Synthetic chair'));
        $reply = TelegramReply::where('method', 'photo')->latest('id')->firstOrFail();
        $this->rejectPhoto = true;
        app(ReplyDelivery::class)->process($reply->id, app(TelegramTransport::class));
        $this->rejectPhoto = false;
        $reply->refresh(); $this->assertSame('send', $reply->method); $this->assertSame('pending', $reply->state);
        $this->assertArrayNotHasKey('photo', $reply->parameters);
        $card = $this->show(); $this->assertNull($card['photo']);
        $this->assertStringContainsString('Synthetic chair', $card['text']);
        $this->assertArrayHasKey('Регион', $card['buttons']);
    }

    public function test_bundle_add_reuses_shared_composition_and_reserves_physical_components(): void
    {
        [$region, $sku] = $this->fixture();
        $warehouse = Warehouse::where('name', 'Synthetic stock')->firstOrFail();
        $root = Product::factory()->create(['name' => 'Synthetic kit root', 'is_variable' => true, 'is_sellable_bundle' => true, 'price' => 0]);
        $g1 = Product::factory()->create(['name' => 'Synthetic group1', 'is_variable' => true]);
        $g2 = Product::factory()->create(['name' => 'Synthetic group2', 'is_variable' => true]);
        $root->sellableBundleGroups()->attach([$g1->id => ['sort_order' => 0], $g2->id => ['sort_order' => 1]]);
        $offer = Product::factory()->create(['name' => 'Synthetic kit offer', 'sku' => 'SYN-KIT', 'parent_product_id' => $root->id, 'price' => 0]);
        $a = Product::factory()->create(['name' => 'Synthetic part A', 'parent_product_id' => $g1->id, 'price' => 19890, 'stock' => 0]);
        $b = Product::factory()->create(['name' => 'Synthetic part B', 'parent_product_id' => $g2->id, 'price' => 5950, 'stock' => 0]);
        app(\App\Services\Product\SellableBundle::class)->saveOfferComposition($offer, [['group_id' => $g1->id, 'product_id' => $a->id, 'quantity' => 1], ['group_id' => $g2->id, 'product_id' => $b->id, 'quantity' => 1]]);
        $warehouse->productStocks()->create(['product_id' => $a->id, 'quantity' => 3]); $warehouse->productStocks()->create(['product_id' => $b->id, 'quantity' => 2]);
        $this->command('/region'); $r = $this->show(); $this->click($this->findButton($r, 'Synthetic region')); $this->show();
        $this->command('/search'); $this->show(); $this->command('SYN-KIT'); $p = $this->show(); $this->click($this->findButton($p, 'Synthetic kit offer'));
        $card = $this->show(); $this->assertStringContainsString('25 840,00 ₽', $card['text']);
        $this->click($this->findButton($card, 'Добавить')); $cart = $this->show();
        $this->assertStringContainsString('25 840,00 ₽', $cart['text']);
        $dialogue = TelegramDialogue::where('chat_id', self::CHAT)->firstOrFail();
        $item = CartProxy::findOrFail($dialogue->cart_id)->items()->sole();
        $this->assertSame($offer->id, (int)$item->product_id); $this->assertSame(1, (int)$item->quantity);
        $this->assertSame([$a->id, $b->id], DB::table('cart_stock_reservations')->where('owner_hash', $dialogue->reservation_owner)->orderBy('product_id')->pluck('product_id')->map(fn ($id) => (int)$id)->all());
    }

    public function test_price_change_wrong_chat_and_stock_limits_do_not_repeat_or_cross_cart(): void
    {
        [$region, $sku, $sibling, $rule] = $this->fixture(1);
        $first = $this->findCard(); $old = $this->findButton($first, 'Добавить');
        $this->click($old, 456788); // wrong chat cannot use the first buyer's callback.
        $this->assertNull(TelegramDialogue::where('chat_id', 456788)->first()->cart_id);
        $rule->update(['amount' => 900]);
        $this->click($old); $changed = $this->show();
        $this->assertStringContainsString('Цена изменилась', $changed['text']);
        $this->assertNull(TelegramDialogue::where('chat_id', self::CHAT)->first()->cart_id);
        $this->click($this->findButton($changed, 'Добавить')); $this->show();
        $other = $this->findCard(456788);
        $this->assertArrayNotHasKey('Добавить 1 шт.', $other['buttons']);
        $this->assertNull(TelegramDialogue::where('chat_id', 456788)->first()->cart_id);
        $firstAgain = $this->findCard(); $this->click($this->findButton($firstAgain, 'Добавить')); $blocked = $this->show();
        $this->assertStringContainsString('Добавление недоступно', $blocked['text']);
        $d = TelegramDialogue::where('chat_id', self::CHAT)->first(); $this->assertSame(1, (int) CartProxy::findOrFail($d->cart_id)->items()->sole()->quantity);
        $webCart = CartProxy::create(['user_id' => null]);
        $this->travel(8)->days(); app(ReplyDelivery::class)->prune();
        $this->assertNull(CartProxy::find($d->cart_id)); $this->assertNotNull(CartProxy::find($webCart->id));
        $this->assertSame(0, DB::table('cart_stock_reservations')->where('owner_hash', $d->reservation_owner)->count());
    }
}
