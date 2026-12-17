<?php

namespace Tests\Feature\Api;

use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Observers\ProductWarehouseStockObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ProductCatalogCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
    }

    public function test_description_change_only_invalidates_assigned_category_and_search_scope(): void
    {
        $category = Category::factory()->create();
        $unrelated = Category::factory()->create();
        $product = Product::factory()->create();
        $product->attachTaxons([$category->id], invalidate: false);

        Cache::forever('catalog_filters_revision:category:'.$category->id, 'category-before');
        Cache::forever('catalog_filters_revision:category:'.$unrelated->id, 'unrelated-before');
        Cache::forever('catalog_filters_revision:all', 'all-before');
        Cache::forever('catalog_search_revision:all', 'search-before');
        Cache::forever('catalog_product_revision:'.$product->id, 'card-before');

        $product->forceFill(['description' => 'Updated product description'])->save();

        $this->assertNotSame('category-before', Cache::get('catalog_filters_revision:category:'.$category->id));
        $this->assertSame('unrelated-before', Cache::get('catalog_filters_revision:category:'.$unrelated->id));
        $this->assertSame('all-before', Cache::get('catalog_filters_revision:all'));
        $this->assertNotSame('search-before', Cache::get('catalog_search_revision:all'));
        $this->assertNotSame('card-before', Cache::get('catalog_product_revision:'.$product->id));
    }

    public function test_category_move_invalidates_old_and_new_categories_including_parent_scopes(): void
    {
        $oldParent = Category::factory()->create();
        $oldChild = Category::factory()->create(['parent_id' => $oldParent->id]);
        $newParent = Category::factory()->create();
        $newChild = Category::factory()->create(['parent_id' => $newParent->id]);
        $product = Product::factory()->create();
        $product->attachTaxons([$oldChild->id], invalidate: false);

        Cache::forever('catalog_filters_revision:category:'.$oldChild->id, 'old-before');
        Cache::forever('catalog_filters_revision:category:'.$newChild->id, 'new-before');

        $product->syncTaxons([$newChild->id]);

        $this->assertContains($oldChild->id, Category::getAllDescendantIdsFor($oldParent->id));
        $this->assertContains($newChild->id, Category::getAllDescendantIdsFor($newParent->id));
        $this->assertNotSame('old-before', Cache::get('catalog_filters_revision:category:'.$oldChild->id));
        $this->assertNotSame('new-before', Cache::get('catalog_filters_revision:category:'.$newChild->id));
    }

    public function test_price_and_stock_have_dynamic_revisions_without_invalidating_static_card_revision(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create();
        $product->attachTaxons([$category->id], invalidate: false);

        Cache::forever('catalog_product_revision:'.$product->id, 'static-before');
        Cache::forever('catalog_price_revision:'.$product->id, 'price-before');
        Cache::forever('fulfillment_product_revision:'.$product->id, 'stock-before');

        $product->forceFill(['price' => (float) $product->price + 100])->save();
        $this->assertSame('static-before', Cache::get('catalog_product_revision:'.$product->id));
        $this->assertNotSame('price-before', Cache::get('catalog_price_revision:'.$product->id));

        Cache::forever('catalog_product_revision:'.$product->id, 'static-before-stock');
        $product->forceFill(['stock' => (float) $product->stock + 1])->save();
        $this->assertSame('static-before-stock', Cache::get('catalog_product_revision:'.$product->id));
        $this->assertNotSame('stock-before', Cache::get('fulfillment_product_revision:'.$product->id));
    }

    public function test_batch_defers_shared_category_invalidation_until_the_batch_finishes(): void
    {
        $category = Category::factory()->create();
        $first = Product::factory()->create();
        $second = Product::factory()->create();
        $first->attachTaxons([$category->id], invalidate: false);
        $second->attachTaxons([$category->id], invalidate: false);
        Cache::forever('catalog_filters_revision:category:'.$category->id, 'before-batch');

        Product::beginCacheInvalidationBatch();
        $first->forceFill(['description' => 'First batch update'])->save();
        $second->forceFill(['description' => 'Second batch update'])->save();

        $this->assertSame('before-batch', Cache::get('catalog_filters_revision:category:'.$category->id));
        Product::endCacheInvalidationBatch();

        $this->assertNotSame('before-batch', Cache::get('catalog_filters_revision:category:'.$category->id));
    }

    public function test_variant_update_invalidates_parent_static_and_price_projections(): void
    {
        $parent = Product::factory()->create(['is_variable' => true]);
        $variant = Product::factory()->create([
            'parent_product_id' => $parent->id,
            'is_variable' => false,
        ]);
        Cache::forever('catalog_product_revision:'.$parent->id, 'parent-static-before');
        Cache::forever('catalog_price_revision:'.$parent->id, 'parent-price-before');

        $variant->forceFill(['price' => (float) $variant->price + 50])->save();

        $this->assertSame('parent-static-before', Cache::get('catalog_product_revision:'.$parent->id));
        $this->assertNotSame('parent-price-before', Cache::get('catalog_price_revision:'.$parent->id));
    }

    public function test_bundle_and_related_changes_invalidate_only_the_affected_cards(): void
    {
        $owner = Product::factory()->create();
        $component = Product::factory()->create();
        $related = Product::factory()->create();
        Cache::forever('catalog_product_revision:'.$owner->id, 'owner-before');
        Cache::forever('catalog_product_revision:'.$component->id, 'component-before');

        $owner->attachBundleProducts([$component->id]);

        $this->assertNotSame('owner-before', Cache::get('catalog_product_revision:'.$owner->id));
        $this->assertSame('component-before', Cache::get('catalog_product_revision:'.$component->id));

        Cache::forever('catalog_product_revision:'.$owner->id, 'owner-related-before');
        Cache::forever('catalog_product_revision:'.$related->id, 'related-before');
        $owner->attachRelatedProduct($related);

        $this->assertNotSame('owner-related-before', Cache::get('catalog_product_revision:'.$owner->id));
        $this->assertNotSame('related-before', Cache::get('catalog_product_revision:'.$related->id));
    }

    public function test_delete_and_activity_change_invalidate_the_product_category(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create();
        $product->attachTaxons([$category->id], invalidate: false);
        Cache::forever('catalog_filters_revision:category:'.$category->id, 'before-state');

        $product->forceFill(['state' => 'draft'])->save();
        $this->assertNotSame('before-state', Cache::get('catalog_filters_revision:category:'.$category->id));

        Cache::forever('catalog_filters_revision:category:'.$category->id, 'before-delete');
        $product->delete();
        $this->assertNotSame('before-delete', Cache::get('catalog_filters_revision:category:'.$category->id));
    }

    public function test_stock_observer_invalidates_only_product_and_warehouse_dynamic_scopes(): void
    {
        Cache::forever('catalog_product_revision:101', 'static-before');
        Cache::forever('fulfillment_product_revision:101', 'product-stock-before');
        Cache::forever('fulfillment_warehouse_revision:11', 'warehouse-before');
        Cache::forever('fulfillment_warehouse_revision:12', 'unrelated-before');

        app(ProductWarehouseStockObserver::class)->invalidateFor([101], [11]);

        $this->assertSame('static-before', Cache::get('catalog_product_revision:101'));
        $this->assertNotSame('product-stock-before', Cache::get('fulfillment_product_revision:101'));
        $this->assertNotSame('warehouse-before', Cache::get('fulfillment_warehouse_revision:11'));
        $this->assertSame('unrelated-before', Cache::get('fulfillment_warehouse_revision:12'));
    }
}
