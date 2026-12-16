<?php

namespace Tests\Feature\Api;

use App\Models\Product\Attribute;
use App\Models\Product\AttributeValue;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Services\Product\AttributeFilterSearch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogFilterSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function attr(string $slug, bool $search = false): Attribute
    {
        return Attribute::create(['slug' => $slug, 'name' => $slug, 'type' => 'text',
            'is_filterable' => true, 'allow_custom_value' => true, 'filter_by_search' => $search]);
    }

    private function value(Product $product, Attribute $attr, string $value): void
    {
        $v = AttributeValue::firstOrCreate(['attribute_id' => $attr->id, 'slug' => md5($value)], ['value' => $value]);
        DB::table('product_product_attributes')->insert([
            'product_id' => $product->id, 'attribute_id' => $attr->id, 'attribute_value_id' => $v->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function root(Category $cat, array $data = []): Product
    {
        $p = Product::factory()->create(array_merge(['parent_product_id' => null, 'price' => 1000], $data));
        $p->taxons()->attach($cat);

        return $p;
    }

    public function test_search_attribute_is_sent_without_values_and_list_attribute_keeps_them(): void
    {
        $cat = Category::factory()->create();
        $product = $this->root($cat);
        $this->value($product, $this->attr('title', true), 'Wardrobe Laguna 800');
        $this->value($product, $this->attr('fabric'), 'cotton');

        $attributes = collect($this->getJson('/api/v1/products?category_slug='.$cat->slug)->assertOk()
            ->json('meta.filters.attributes'))->keyBy('slug');
        $this->assertTrue($attributes['title']['filter_by_search']);
        $this->assertSame([], $attributes['title']['values']);
        $this->assertFalse($attributes['fabric']['filter_by_search']);
        $this->assertSame('cotton', $attributes['fabric']['values'][0]['name']);
    }

    public function test_search_matches_part_of_own_or_inherited_value_ignoring_case(): void
    {
        $cat = Category::factory()->create();
        $title = $this->attr('title', true);
        $simple = $this->root($cat);
        $this->value($simple, $title, 'Wardrobe Laguna 800');
        $other = $this->root($cat);
        $this->value($other, $title, 'Sofa Nord');
        $parent = $this->root($cat, ['is_variable' => true]);
        $this->value($parent, $title, 'Wardrobe Brooklyn');
        $offer = Product::factory()->create(['parent_product_id' => $parent->id, 'state' => 'active', 'price' => 1000]);

        $ids = collect($this->getJson('/api/v1/products?category_slug='.$cat->slug.'&attribute_search[title]=wardrobe')
            ->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$simple->id, $offer->id], $ids);
        $this->getJson('/api/v1/products/count?category_slug='.$cat->slug.'&attribute_search[title]=laguna')
            ->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/products/count?category_slug='.$cat->slug.'&attribute_search[title]=100%25')
            ->assertOk()->assertJsonPath('total', 0);
    }

    public function test_sync_follows_threshold_both_ways(): void
    {
        $product = Product::factory()->create();
        $crowded = $this->attr('crowded');
        $shrunk = $this->attr('shrunk');
        $shrunk->forceFill(['filter_by_search' => true])->save();
        $manufacturer = $this->attr(Attribute::SLUG_MANUFACTURER);
        foreach (range(0, AttributeFilterSearch::THRESHOLD) as $value) {
            $this->value($product, $crowded, (string) $value);
            $this->value($product, $manufacturer, (string) $value);
        }
        $this->value($product, $shrunk, 'a');

        $this->assertSame(2, app(AttributeFilterSearch::class)->sync());
        $this->assertTrue($crowded->fresh()->filter_by_search);
        $this->assertFalse($shrunk->fresh()->filter_by_search);
        $this->assertFalse($manufacturer->fresh()->filter_by_search);
        $this->assertSame(0, app(AttributeFilterSearch::class)->sync());
    }
}
