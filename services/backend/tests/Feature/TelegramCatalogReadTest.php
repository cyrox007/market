<?php

namespace Tests\Feature;

use App\Models\Inventory\Warehouse;
use App\Models\Pricing\PricingRule;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Models\User;
use App\Services\Pricing\PricingEngine;
use App\Services\Product\SellableBundle;
use App\Services\Telegram\BotProfile;
use App\Services\Telegram\PublicMediaUrl;
use App\Services\Telegram\TelegramCatalog;
use App\Services\Telegram\TelegramTransport;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

final class TelegramCatalogReadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_bounded_pages_and_exact_public_offers_from_existing_category_and_search_scopes(): void
    {
        $catalog = app(TelegramCatalog::class);
        $root = Category::factory()->create(['name' => 'Root synthetic', 'priority' => 1]);
        $child = Category::factory()->create(['name' => 'Child synthetic', 'parent_id' => $root->id]);
        $hiddenCategory = Category::factory()->inactive()->create(['parent_id' => $root->id]);
        $hiddenChild = Category::factory()->create(['parent_id' => $hiddenCategory->id]);
        $parent = Product::factory()->create(['name' => 'Synthetic collection', 'is_variable' => true]);
        $parent->taxons()->attach($child);
        $a = Product::factory()->create(['name' => 'Synthetic A', 'parent_product_id' => $parent->id, 'sku' => 'CAT-101', 'external_id' => 'external-search-only']);
        $b = Product::factory()->create(['name' => 'Synthetic B', 'parent_product_id' => $parent->id, 'sku' => 'CAT-102']);
        $draft = Product::factory()->create(['name' => 'Synthetic draft', 'parent_product_id' => $parent->id, 'state' => 'draft']);
        $component = Product::factory()->create(['name' => 'Synthetic component', 'parent_product_id' => $parent->id, 'sold_only_in_bundle' => true]);
        $inactiveParent = Product::factory()->create(['name' => 'Synthetic draft root', 'is_variable' => true, 'state' => 'draft']);
        $inactiveOffer = Product::factory()->create(['name' => 'Synthetic hidden offer', 'parent_product_id' => $inactiveParent->id]);
        $region = ShippingLocation::factory()->create(['name' => 'Visible synthetic region', 'sort_order' => 1, 'is_active' => true, 'type' => 'region']);
        $inactiveRegion = ShippingLocation::factory()->create(['name' => 'Inactive synthetic region', 'is_active' => false, 'type' => 'region']);
        ShippingLocation::factory()->create(['name' => 'Synthetic locality', 'type' => 'locality', 'is_active' => true]);
        foreach (range(1, 6) as $i) {
            $sku = Product::factory()->create(['name' => 'Synthetic simple '.$i]);
            $sku->taxons()->attach($child);
        }
        self::assertContains($region->id, array_column($catalog->regions()['items'], 'id'));
        self::assertNotContains($inactiveRegion->id, array_column($catalog->regions()['items'], 'id'));
        self::assertContains($child->id, array_column($catalog->categories(1, $root->id)['items'], 'id'));
        self::assertNotContains($hiddenCategory->id, array_column($catalog->categories(1, $root->id)['items'], 'id'));
        self::assertSame([], $catalog->categories(1, $hiddenCategory->id)['items']);
        self::assertSame([], $catalog->products(null, $hiddenChild->id)['items']);
        $first = $catalog->products('Synthetic', $root->id, 1, $region->id);
        $second = $catalog->products('Synthetic', $root->id, 2, $region->id);
        self::assertCount(5, $first['items']);
        self::assertTrue($first['has_more']);
        self::assertCount(3, $second['items']);
        self::assertFalse($second['has_more']);
        $ids = array_merge(array_column($first['items'], 'id'), array_column($second['items'], 'id'));
        self::assertCount(8, array_unique($ids));
        foreach ([$parent, $draft, $component, $inactiveOffer] as $hidden) {
            self::assertNotContains($hidden->id, $ids);
            self::assertNull($catalog->card($hidden->id));
        }
        self::assertSame([$a->id, $b->id], array_column($catalog->variants($a->id)['items'], 'id'));
        self::assertSame([], $catalog->variants($inactiveOffer->id)['items']);
        self::assertSame([], $catalog->products('Synthetic', null, 1, $inactiveRegion->id)['items']);
        self::assertNull($catalog->card($a->id, $inactiveRegion->id));
        self::assertSame(['id' => $a->id, 'label' => 'Synthetic A', 'sku' => 'CAT-101'], $catalog->products('external-search-only')['items'][0]);
        self::assertSame([$b->id], array_column($catalog->products('CAT-102')['items'], 'id'));
        self::assertSame(100, $catalog->products(null, null, 999)['page']);
        self::assertFalse($catalog->products(null, null, 999)['has_more']);
        try {
            $catalog->products(str_repeat('x', 121));
            self::fail('Oversized search must fail.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        Http::assertNothingSent();
    }

    public function test_card_uses_current_guest_region_price_and_canonical_stock_even_under_private_context(): void
    {
        $sku = Product::factory()->create(['name' => 'Synthetic chair', 'sku' => 'SYN-CHAIR', 'price' => 1000, 'length' => 10, 'width' => 20, 'height' => 30]);
        $region = ShippingLocation::factory()->create(['type' => 'region', 'is_active' => true, 'code' => '12345']);
        $otherRegion = ShippingLocation::factory()->create(['type' => 'region', 'is_active' => true, 'code' => '65432']);
        $warehouse = Warehouse::create(['name' => 'Synthetic stock', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
        $warehouse->productStocks()->create(['product_id' => $sku->id, 'quantity' => 3]);
        config(['address_directory.base_url' => 'https://address.example.test']);
        Http::fake(['https://address.example.test/api/v2/address/hierarchy/12345' => Http::response([
            'target' => ['kind' => 'region', 'externalId' => '12345', 'name' => 'Synthetic region', 'kladrCode' => '12345'],
            'path' => [], 'label' => 'Synthetic region',
        ])]);
        $warehouse->deliveryProfiles()->create(['name' => 'Synthetic area', 'coverage_type' => 'locations', 'directory_territories' => [['kind' => 'region', 'externalId' => '12345']], 'base_price' => 50, 'service_tariffs' => [], 'delivery_days_min' => 1, 'delivery_days_max' => 3]);
        Http::assertSentCount(1); // only fixture coverage verification
        $baseRule = ['name' => 'Synthetic rule', 'is_active' => true, 'target_type' => 'products', 'product_ids' => [$sku->id], 'adjustment_type' => 'fixed_price'];
        PricingRule::create($baseRule + ['priority' => 10, 'audience_type' => 'guests', 'location_ids' => [$region->id], 'amount' => 800]);
        PricingRule::create($baseRule + ['priority' => 20, 'audience_type' => 'registered', 'amount' => 500]);
        $customer = User::factory()->create();
        $link = PrivatePriceLink::create(['name' => 'Synthetic private price', 'product_id' => $sku->id, 'price' => 321, 'expires_at' => now()->addDay()]);
        $link->rotateToken();
        $request = request();
        $request->setLaravelSession(app('session')->driver());
        $request->attributes->set('pricing_customer', $customer);
        $request->attributes->set('private_offer_line_hashes', [$link->token_hash]);
        $request->attributes->set('warehouse_destination', ['specified' => true, 'path' => [['kind' => 'region', 'externalId' => 'unrelated']], 'location_ids' => [], 'point' => null]);
        $oldDestination = $request->attributes->get('warehouse_destination');
        self::assertSame(321.0, app(PricingEngine::class)->price($sku, $region));
        $catalog = app(TelegramCatalog::class);
        $card = $catalog->card($sku->id, $region->id);
        self::assertSame(['id','name','sku','price','stock','available','photo','characteristics','has_variants'], array_keys($card));
        self::assertSame(800.0, $card['price']);
        self::assertSame(3.0, $card['stock']);
        self::assertTrue($card['available']);
        self::assertFalse($card['has_variants']);
        self::assertContains(['name' => 'Размеры (ДxШxВ)', 'value' => '10 x 20 x 30 см'], $card['characteristics']);
        $cardOther = $catalog->card($sku->id, $otherRegion->id);
        self::assertSame(1000.0, $cardOther['price']);
        self::assertSame(0.0, $cardOther['stock']);
        self::assertFalse($cardOther['available']);
        self::assertSame($customer, $request->attributes->get('pricing_customer'));
        self::assertSame([$link->token_hash], $request->attributes->get('private_offer_line_hashes'));
        self::assertSame($oldDestination, $request->attributes->get('warehouse_destination'));
        self::assertSame(321.0, app(PricingEngine::class)->price($sku, $region));
        Http::assertSentCount(1); // catalogue itself never requests address directory

    }

    public function test_concrete_virtual_kit_price_and_sets_use_shared_bundle_projection(): void
    {
        $root = Product::factory()->create(['name' => 'Synthetic kit root', 'is_variable' => true, 'is_sellable_bundle' => true, 'price' => 0]);
        $groupOne = Product::factory()->create(['name' => 'Synthetic group one', 'is_variable' => true]);
        $groupTwo = Product::factory()->create(['name' => 'Synthetic group two', 'is_variable' => true]);
        $root->sellableBundleGroups()->attach([$groupOne->id => ['sort_order' => 0], $groupTwo->id => ['sort_order' => 1]]);
        $offer = Product::factory()->create(['name' => 'Synthetic kit offer', 'parent_product_id' => $root->id, 'price' => 0]);
        $sibling = Product::factory()->create(['name' => 'Synthetic other kit', 'parent_product_id' => $root->id, 'price' => 0]);
        $partOne = Product::factory()->create(['name' => 'Synthetic part 1', 'parent_product_id' => $groupOne->id, 'price' => 19890, 'stock' => 0]);
        $partTwo = Product::factory()->create(['name' => 'Synthetic part 2', 'parent_product_id' => $groupTwo->id, 'price' => 5950, 'stock' => 0]);
        app(SellableBundle::class)->saveOfferComposition($offer, [
            ['group_id' => $groupOne->id, 'product_id' => $partOne->id, 'quantity' => 1],
            ['group_id' => $groupTwo->id, 'product_id' => $partTwo->id, 'quantity' => 1],
        ]);
        $warehouse = Warehouse::create(['name' => 'Synthetic kit warehouse', 'source_type' => 'physical', 'stock_mode' => 'quantity', 'is_active' => true]);
        $warehouse->productStocks()->create(['product_id' => $partOne->id, 'quantity' => 4]);
        $warehouse->productStocks()->create(['product_id' => $partTwo->id, 'quantity' => 2]);
        $catalog = app(TelegramCatalog::class);
        self::assertNull($catalog->card($root->id));
        $card = $catalog->card($offer->id);
        self::assertSame(25840.0, $card['price']);
        self::assertSame(2.0, $card['stock']);
        self::assertTrue($card['available']);
        self::assertTrue($card['has_variants']);
        $unconfigured = $catalog->card($sibling->id);
        self::assertNull($unconfigured['price']);
        self::assertFalse($unconfigured['available']);
        Http::assertNothingSent();
    }

    public function test_real_media_projection_and_transport_are_disabled_until_approved_public_disk_origin(): void
    {
        $sku = Product::factory()->create(['name' => 'Synthetic photo']);
        config(['filesystems.disks.public.url' => 'https://catalog.example.test/storage']);
        Storage::fake('public', ['url' => 'https://catalog.example.test/storage', 'visibility' => 'public']);
        // Real MediaLibrary row with synthetic bytes on isolated fake disk.
        $media = $sku->media()->create(['collection_name' => 'images', 'name' => 'Synthetic photo', 'file_name' => 'fixture.png', 'mime_type' => 'image/png', 'disk' => 'public', 'conversions_disk' => 'public', 'size' => 5, 'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => []]);
        Storage::disk('public')->put($media->id.'/fixture.png', 'dummy');
        $catalog = app(TelegramCatalog::class);
        self::assertNull($catalog->card($sku->id)['photo']);
        config(['telegram.public_media_origin' => 'https://catalog.example.test']);
        $url = $catalog->card($sku->id)['photo'];
        self::assertSame($media->getUrl(), $url);
        self::assertTrue(PublicMediaUrl::accepts($url));
        config(['telegram.enabled' => true, 'telegram.bots.test' => ['id' => 123456, 'token' => '123456:synthetic_token_not_real_abcdefghijklmnop', 'secret' => str_repeat('s', 32)]]);
        $bot = BotProfile::fromConfig('test');
        $transport = app(TelegramTransport::class);
        $endpoint = 'https://api.telegram.org/bot123456:synthetic_token_not_real_abcdefghijklmnop/sendPhoto';
        Http::fake([$endpoint => Http::response(['ok' => true, 'result' => ['message_id' => 17]])]);
        foreach (['https://other.example.test/storage/photo.png', 'http://catalog.example.test/storage/photo.png', 'https://catalog.example.test/file.png', 'https://catalog.example.test/storage-other/photo.png', 'https://catalog.example.test/storage/photo.png?private=1', 'https://catalog.example.test/storage/../other/photo.png', 'https://catalog.example.test/storage/%2e%2e/photo.png', 'https://catalog.example.test/storage/x%2fother.png', 'https://catalog.example.test/storage/%252e%252e/other.png'] as $badUrl) {
            self::assertFalse(PublicMediaUrl::accepts($badUrl));
            try {
                $transport->sendPhoto($bot, 123, $badUrl, 'synthetic');
                self::fail('Unapproved photo must not reach transport.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        Http::assertNothingSent();
        $result = $transport->sendPhoto($bot, 123, $url, '<b>literal</b>');
        self::assertSame('sent', $result->status);
        self::assertSame(17, $result->messageId);
        Http::assertSent(fn (Request $request) => $request->url() === $endpoint && $request->data() === ['chat_id' => 123, 'photo' => $url, 'caption' => '<b>literal</b>']);
        Http::assertSentCount(1);
    }
}
