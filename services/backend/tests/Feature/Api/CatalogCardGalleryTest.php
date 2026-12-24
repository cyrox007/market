<?php

namespace Tests\Feature\Api;

use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Product\ProductCollection;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class CatalogCardGalleryTest extends TestCase
{
    private function attachImage(Product $owner, string $name, int $order = 1, bool $thumb = true, string $collection = 'gallery'): Media
    {
        return $owner->media()->create([
            'collection_name' => $collection,
            'name' => $name,
            'file_name' => $name.'.jpg',
            'mime_type' => 'image/jpeg',
            'disk' => 'public',
            'conversions_disk' => 'public',
            'size' => 100,
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => ['thumb' => $thumb],
            'responsive_images' => [],
            'order_column' => $order,
        ]);
    }

    public function test_catalog_and_search_return_only_ordered_available_secondary_thumbnails(): void
    {
        $product = Product::factory()->create(['name' => 'Витрина Галерея', 'state' => 'active']);
        $cover = $this->attachImage($product, 'cover', collection: 'images');
        $this->attachImage($product, 'pending', order: 0, thumb: false);
        $expected = [$this->attachImage($product, 'first')];
        $this->attachImage($product, 'last', 7);
        $expected[] = $this->attachImage($product, 'same-order');
        foreach (range(2, 5) as $order) {
            $expected[] = $this->attachImage($product, 'photo-'.$order, $order);
        }
        $urls = array_map(fn (Media $image) => $image->getUrl('thumb'), array_slice($expected, 0, 5));
        $category = Category::factory()->create();
        $product->taxons()->attach($category);

        foreach ([
            '/api/v1/products?category_slug='.$category->slug,
            '/api/v1/products/search?q='.rawurlencode('Витрина Галерея'),
        ] as $url) {
            $this->getJson($url.'&include_filters=false')->assertOk()
                ->assertJsonPath('data.0.id', $product->id)
                ->assertJsonPath('data.0.image', $cover->getUrl())
                ->assertJsonPath('data.0.thumbnail', $cover->getUrl('thumb'))
                ->assertJsonPath('data.0.card_gallery', $urls);
        }
    }

    public function test_collection_cards_inherit_available_gallery_thumbnails_from_their_cover_owner(): void
    {
        $parent = Product::factory()->create(['state' => 'active', 'is_variable' => true]);
        $variant = Product::factory()->create(['state' => 'active', 'parent_product_id' => $parent->id]);
        $cover = $this->attachImage($parent, 'featured-cover', collection: 'images');
        $photo = $this->attachImage($parent, 'featured-gallery');
        $this->attachImage($parent, 'featured-pending', thumb: false);
        foreach (['featured', 'new', 'sale', 'seasonal'] as $slug) {
            $collection = ProductCollection::create([
                'name' => $slug, 'slug' => $slug, 'is_auto' => false, 'is_active' => true, 'limit' => 12,
            ]);
            $collection->products()->attach($variant->id);
        }

        foreach (['featured', 'new', 'sale', 'collections/seasonal'] as $path) {
            $this->getJson('/api/v1/products/'.$path)->assertOk()
                ->assertJsonPath('data.0.id', $variant->id)
                ->assertJsonPath('data.0.thumbnail', $cover->getUrl('thumb'))
                ->assertJsonPath('data.0.image_hd', $cover->getAvailableUrl(['hd']))
                ->assertJsonPath('data.0.card_gallery', [$photo->getUrl('thumb')]);
        }
    }

    public function test_offers_use_gallery_only_from_the_owner_of_the_cover(): void
    {
        $category = Category::factory()->create();
        $parent = Product::factory()->create(['state' => 'active', 'is_variable' => true]);
        $parent->taxons()->attach($category);
        $parentCover = $this->attachImage($parent, 'parent-cover', collection: 'images');
        $parentPhoto = $this->attachImage($parent, 'parent-gallery');
        $own = Product::factory()->create(['state' => 'active', 'parent_product_id' => $parent->id]);
        $ownCover = $this->attachImage($own, 'offer-cover', collection: 'images');
        $ownPhoto = $this->attachImage($own, 'offer-gallery');
        $inherited = Product::factory()->create(['state' => 'active', 'parent_product_id' => $parent->id]);
        $this->attachImage($inherited, 'not-used-with-parent-cover');
        $empty = Product::factory()->create(['state' => 'active']);
        $empty->taxons()->attach($category);

        DB::enableQueryLog();
        try {
            $cards = collect($this->getJson('/api/v1/products?category_slug='.$category->slug.'&include_filters=false')
                ->assertOk()->json('data'))->keyBy('id');
            $mediaQueries = array_values(array_filter(DB::getQueryLog(), fn (array $query) => preg_match('/\bfrom\s+["`]?media\b/i', $query['query'])));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->assertSame($ownCover->getUrl('thumb'), $cards[$own->id]['thumbnail']);
        $this->assertSame([$ownPhoto->getUrl('thumb')], $cards[$own->id]['card_gallery']);
        $this->assertSame($parentCover->getUrl('thumb'), $cards[$inherited->id]['thumbnail']);
        $this->assertSame([$parentPhoto->getUrl('thumb')], $cards[$inherited->id]['card_gallery']);
        $this->assertArrayNotHasKey('card_gallery', $cards[$empty->id]);
        $this->assertCount(2, $mediaQueries, 'Медиа товаров и родителей загружаются двумя пакетными запросами');
        foreach ($mediaQueries as $query) {
            $this->assertMatchesRegularExpression('/\bmodel_id["`]?\s+in\s*\(/i', $query['query']);
        }

        $detail = $this->getJson('/api/v1/products/'.$own->slug.'?_list_view=1&include_catalog_card_gallery=1')
            ->assertOk()->assertJsonMissingPath('product.card_gallery');
        $this->assertSame($ownCover->getUrl('hd'), $detail->json('product.images.0'));
    }
}
