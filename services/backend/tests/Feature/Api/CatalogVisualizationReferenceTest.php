<?php

namespace Tests\Feature\Api;

use App\Models\Product\Product;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class CatalogVisualizationReferenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_matrix_of_seventeen_catalog_positions_via_public_route(): void
    {
        $fixture = [];
        foreach (['Диван', 'Шкаф', 'Кровать', 'Стол', 'Стул'] as $name) {
            foreach ([0, 1] as $style) {
                $sku = Product::factory()->create(['name' => "$name $style", 'external_id' => 'PRIVATE-'.$name.$style]);
                $media = $this->photo($sku, $this->png(320 + $style, 300, $style));
                $fixture[] = [$sku, 'candidate', $media];
            }
        }
        $parent = Product::factory()->create(['is_variable' => true]);
        $this->photo($parent, $this->png(400, 400, 2));
        for ($i = 0; $i < 4; $i++) {
            $sku = Product::factory()->create(['parent_product_id' => $parent->id]);
            $media = $i < 2 ? $this->photo($sku, $this->png(320, 300, $i)) : null;
            $fixture[] = [$sku, $media ? 'candidate' : 'inherited_photo_only', $media];
        }
        $kit = Product::factory()->create(['is_sellable_bundle' => true]);
        $this->photo($kit, $this->png());
        $fixture[] = [$kit, 'bundle_not_supported', null];
        $kitRoot = Product::factory()->create(['is_variable' => true, 'is_sellable_bundle' => true]);
        $kitOffer = Product::factory()->create(['parent_product_id' => $kitRoot->id]);
        $this->photo($kitOffer, $this->png());
        $fixture[] = [$kitOffer, 'bundle_not_supported', null];
        $fixture[] = [Product::factory()->create(), 'no_own_photo', null];
        self::assertCount(17, $fixture);
        foreach ($fixture as [$sku, $status, $media]) {
            $response = $this->getJson($this->routeFor($sku))->assertOk()
                ->assertJsonPath('product_id', $sku->id)->assertJsonPath('parent_id', $sku->parent_product_id)
                ->assertJsonPath('sku', $sku->sku)->assertJsonPath('status', $status)
                ->assertJsonCount($media ? 1 : 0, 'references')
                ->assertJsonMissingPath('price')->assertJsonMissingPath('external_id')->assertJsonMissingPath('stock');
            if ($media) {
                $response->assertJsonPath('references.0.media_id', $media->id)
                    ->assertJsonPath('references.0.sha256', hash('sha256', Storage::disk('public')->get($media->getPathRelativeToRoot())))
                    ->assertJsonPath('references.0.source', 'own_catalog_photo');
            }
        }
        $this->getJson($this->routeFor($parent))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_hidden_inactive_bundle_only_and_nonexistent_skus_do_not_expose_media(): void
    {
        $disabledParent = Product::factory()->create(['state' => 'inactive', 'is_variable' => true]);
        $bundleOnlyParent = Product::factory()->create(['sold_only_in_bundle' => true, 'is_variable' => true]);
        foreach ([
            Product::factory()->create(['state' => 'inactive']),
            Product::factory()->create(['parent_product_id' => $disabledParent->id]),
            Product::factory()->create(['sold_only_in_bundle' => true]),
            Product::factory()->create(['parent_product_id' => $bundleOnlyParent->id]),
        ] as $sku) {
            $this->photo($sku, $this->png());
            $this->getJson($this->routeFor($sku))->assertNotFound()->assertJsonMissingPath('references');
        }
        $this->getJson('/api/v1/products/999999999/visualization-reference')->assertNotFound();
        $this->getJson('/api/v1/products/9999999999999999999999/visualization-reference')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_real_file_header_and_bytes_not_metadata_determine_reference_and_digest(): void
    {
        $sku = Product::factory()->create();
        $media = $this->photo($sku, $this->png());
        $uri = $this->routeFor($sku);
        $first = $this->getJson($uri)->assertOk()->assertJsonPath('references.0.width', 320)
            ->assertJsonPath('references.0.height', 300)->json('references.0.sha256');
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $this->png(330, 300));
        $second = $this->getJson($uri)->assertOk()->assertJsonPath('references.0.width', 330)->json('references.0.sha256');
        self::assertNotSame($first, $second);
        foreach (['bad image', $this->png(100, 100), str_repeat('x', 8 * 1024 * 1024 + 1)] as $invalid) {
            Storage::disk('public')->put($media->getPathRelativeToRoot(), $invalid);
            $this->getJson($uri)->assertOk()->assertJsonPath('status', 'no_usable_photo')->assertJsonCount(0, 'references');
        }
        Storage::disk('public')->delete($media->getPathRelativeToRoot());
        $this->getJson($uri)->assertOk()->assertJsonPath('status', 'no_usable_photo');
        $media->update(['disk' => 'local']);
        Storage::disk('local')->put($media->getPathRelativeToRoot(), $this->png());
        $this->getJson($uri)->assertOk()->assertJsonPath('status', 'no_usable_photo')->assertJsonCount(0, 'references');
        Http::assertNothingSent();
    }

    public function test_gallery_order_and_limit_are_stable_and_do_not_accept_supplied_media_ids(): void
    {
        $sku = Product::factory()->create();
        $other = Product::factory()->create();
        $foreign = $this->photo($other, $this->png());
        $main = $this->photo($sku, $this->png());
        $late = $this->photo($sku, $this->png(), 'gallery', 9);
        $early = $this->photo($sku, $this->png(), 'gallery', 1);
        $middle = $this->photo($sku, $this->png(), 'gallery', 4);
        $result = $this->getJson($this->routeFor($sku).'?media_id='.$foreign->id.'&url=https://example.test/never-fetch')
            ->assertOk()->assertJsonCount(3, 'references')->json('references');
        self::assertSame([$main->id, $early->id, $middle->id], array_column($result, 'media_id'));
        self::assertNotContains($late->id, array_column($result, 'media_id'));
        Http::assertNothingSent();
    }

    private function routeFor(Product $product): string
    {
        return '/api/v1/products/'.$product->id.'/visualization-reference';
    }

    private function png(int $width = 320, int $height = 300, int $tone = 0): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 180, 90 + $tone, 60));
        ob_start(); imagepng($image); $bytes = ob_get_clean(); imagedestroy($image);
        return $bytes;
    }

    private function photo(Product $product, string $bytes, string $collection = 'images', int $order = 1): Media
    {
        $media = $product->media()->create([
            'collection_name' => $collection, 'name' => 'Synthetic', 'file_name' => 'fixture.png', 'mime_type' => 'image/png',
            'disk' => 'public', 'conversions_disk' => 'public', 'size' => strlen($bytes), 'order_column' => $order,
            'manipulations' => [], 'custom_properties' => [], 'generated_conversions' => [], 'responsive_images' => [],
        ]);
        Storage::disk('public')->put($media->getPathRelativeToRoot(), $bytes);
        return $media;
    }
}
