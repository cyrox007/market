<?php

namespace App\Services\Product;

use App\Models\Product\Product;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Read-only AI-01 preflight. A reference candidate is not a verified cutout or permission to export it. */
final class CatalogVisualizationReference
{
    private const MAX_MEDIA = 3;
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_PIXELS = 24_000_000;
    private const MIME = ['image/jpeg', 'image/png', 'image/webp'];

    public function resolve(int $productId): array
    {
        // Same SKU eligibility scope as the storefront and Telegram catalogue. No implicit default offer.
        $product = Product::query()->catalogItems()->soldSeparately()
            ->with(['media', 'parentProduct.media'])->findOrFail($productId);
        $identity = [
            'product_id' => (int) $product->id,
            'parent_id' => $product->parent_product_id === null ? null : (int) $product->parent_product_id,
            'sku' => (string) $product->sku,
            'name' => (string) $product->name,
            'slug' => (string) $product->slug,
        ];
        $references = [];
        $status = 'no_own_photo';
        if ($product->is_sellable_bundle || $product->parentProduct?->is_sellable_bundle) {
            $status = 'bundle_not_supported';
        } else {
            $own = collect([$product->getFirstMedia('images')])->filter()
                ->concat($product->getOrderedGalleryMedia());
            if ($own->isEmpty() && $product->parentProduct?->hasImage()) {
                // The inherited storefront photo may show another colour or construction.
                $status = 'inherited_photo_only';
            } elseif ($own->isNotEmpty()) {
                foreach ($own->take(self::MAX_MEDIA) as $media) {
                    $reference = $this->reference($media);
                    if ($reference !== null) {
                        $references[] = $reference;
                    }
                }
                $status = $references === [] ? 'no_usable_photo' : 'candidate';
            }
        }

        return $identity + ['status' => $status, 'references' => $references];
    }

    private function reference(Media $media): ?array
    {
        // AI-01 deliberately supports only the existing local public disk. No HTTP, cloud or private files.
        if ($media->disk !== 'public' || config('filesystems.disks.public.driver') !== 'local'
            || config('filesystems.disks.public.visibility') !== 'public'
            || ! in_array($media->mime_type, self::MIME, true)) {
            return null;
        }
        $disk = Storage::disk('public');
        $root = realpath($disk->path(''));
        $path = realpath($disk->path($media->getPathRelativeToRoot()));
        if ($root === false || $path === false || ! str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
            || ! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $size = @filesize($path);
        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $image = @getimagesizefromstring($bytes);
        if ($image === false || $image['mime'] !== $media->mime_type || $image[0] < 256 || $image[1] < 256
            || $image[0] * $image[1] > self::MAX_PIXELS) {
            return null;
        }

        return [
            'media_id' => (int) $media->id,
            'source' => 'own_catalog_photo',
            'sha256' => hash('sha256', $bytes),
            'bytes' => strlen($bytes),
            'mime_type' => $image['mime'],
            'width' => $image[0],
            'height' => $image[1],
            // No local path, access token, external ID, or arbitrary input URL is returned.
        ];
    }
}
