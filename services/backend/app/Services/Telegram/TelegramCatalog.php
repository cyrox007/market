<?php

namespace App\Services\Telegram;

use App\Http\Resources\ProductResource;
use App\Models\Product\Category;
use App\Models\Product\Product;
use App\Models\Shipping\ShippingLocation;
use App\Services\Pricing\PrivateOfferAccess;
use App\Services\Shipping\WarehouseCoverage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Bounded public catalogue projection for an unauthenticated Telegram buyer. */
final class TelegramCatalog
{
    private const PAGE_SIZE = 5;
    private const PAGE_LIMIT = 100;

    public function regions(int $page = 1): array
    {
        return $this->page(ShippingLocation::query()->where('type', 'region')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id'), $page, fn ($region) => ['id' => (int) $region->id, 'label' => $this->label($region->name)]);
    }

    public function categories(int $page = 1, ?int $parentId = null): array
    {
        if ($parentId !== null && ! $this->publicCategory($parentId)) {
            return $this->emptyPage($page);
        }
        $categories = Category::active()->where('parent_id', $parentId)->orderBy('priority')->orderBy('name')->orderBy('id');

        return $this->page($categories, $page, fn ($category) => ['id' => (int) $category->id, 'label' => $this->label($category->name)]);
    }

    public function products(?string $query = null, ?int $categoryId = null, int $page = 1, ?int $regionId = null): array
    {
        if (($regionId !== null && ! $this->region($regionId)) || ($categoryId !== null && ! $this->publicCategory($categoryId))) {
            return $this->emptyPage($page);
        }
        $products = $this->publicProducts();
        if ($categoryId !== null) {
            $products->inCategory($categoryId);
        }
        if ($query !== null) {
            if (! mb_check_encoding($query, 'UTF-8') || mb_strlen($query, 'UTF-8') > 120 || preg_match('/[\\x00-\\x1f\\x7f]/', $query)) {
                throw new InvalidArgumentException('Invalid Telegram catalogue search.');
            }
            $query = trim($query);
            if ($query !== '') {
                if (mb_strlen($query) < 2 || str_contains($query, '%') || ! preg_match('/[\p{L}\p{N}]/u', $query) || count(preg_split('/\\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: []) > 8) {
                    throw new InvalidArgumentException('Invalid Telegram catalogue search.');
                }
                $products->search($query);
            }
        }

        return $this->productPage($products, $page);
    }

    public function variants(int $skuId, int $page = 1, ?int $regionId = null): array
    {
        if ($regionId !== null && ! $this->region($regionId)) {
            return $this->emptyPage($page);
        }
        $sku = $this->publicProducts()->find($skuId);
        if (! $sku || ! $sku->isVariant()) {
            return $this->emptyPage($page);
        }

        return $this->productPage($this->publicProducts()->where('parent_product_id', $sku->parent_product_id), $page);
    }

    public function card(int $skuId, ?int $regionId = null): ?array
    {
        $region = $this->region($regionId);
        if ($regionId !== null && ! $region) {
            return null;
        }
        $sku = $this->publicProducts()->with(['media', 'parentProduct.media', 'attributeValues.attribute'])->find($skuId);
        if (! $sku) {
            return null;
        }
        $attributes = request()->attributes;
        $guestContext = [
            'pricing_customer' => null,
            'warehouse_destination' => app(WarehouseCoverage::class)->destination($region),
        ];
        $previous = [];
        foreach ($guestContext as $key => $value) {
            $previous[$key] = [$attributes->has($key), $attributes->get($key)];
            $attributes->set($key, $value);
        }
        try {
            $view = Request::create('/telegram/catalog/card', 'GET', ['_region' => $region, '_region_id' => $region?->id]);
            $data = app(PrivateOfferAccess::class)->withoutGrants(fn () => (new ProductResource($sku))->toArray($view));
        } finally {
            foreach ($previous as $key => [$present, $value]) {
                if ($present) {
                    $attributes->set($key, $value);
                } else {
                    $attributes->remove($key);
                }
            }
        }
        if (! $data['is_visible_in_region']) {
            return null;
        }
        $configured = $data['is_bundle_configured'] !== false;
        $photo = $data['image'];
        $media = $sku->getFirstMedia('images') ?? ($sku->isVariant() ? $sku->parentProduct?->getFirstMedia('images') : null);
        $photo = $media && $media->disk === 'public' && in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true)
            && is_string($photo) && PublicMediaUrl::accepts($photo) ? $photo : null;
        $characteristics = [];
        foreach ($data['specifications'] as $slug => $value) {
            if (is_scalar($value) && isset($data['specification_names'][$slug])) {
                $characteristics[] = ['name' => $this->label((string) $data['specification_names'][$slug]), 'value' => mb_substr((string) $value, 0, 200)];
            }
            if (count($characteristics) >= 10) {
                break;
            }
        }

        return [
            'id' => (int) $sku->id,
            'name' => $this->label($data['name']),
            'sku' => (string) $data['sku'],
            'price' => $configured ? (float) $data['price'] : null,
            'stock' => $data['stock_known'] ? (float) $data['stock'] : null,
            'available' => $configured && ($data['in_stock'] || $data['available_to_order']),
            'photo' => $photo,
            'characteristics' => $characteristics,
            'has_variants' => $sku->isVariant() && $this->publicProducts()->where('parent_product_id', $sku->parent_product_id)->whereKeyNot($sku->id)->exists(),
        ];
    }

    private function publicProducts(): Builder
    {
        return Product::query()->catalogItems()->soldSeparately();
    }

    private function region(?int $id): ?ShippingLocation
    {
        return $id === null ? null : ShippingLocation::query()->where('type', 'region')->where('is_active', true)->find($id);
    }

    private function publicCategory(int $id): bool
    {
        // A direct selection cannot expose a child of a disabled category.
        for ($depth = 0; $depth < 32; $depth++) {
            $category = Category::active()->find($id, ['id', 'parent_id']);
            if (! $category) {
                return false;
            }
            if ($category->parent_id === null) {
                return true;
            }
            $id = (int) $category->parent_id;
        }

        return false;
    }

    private function productPage(Builder $products, int $page): array
    {
        return $this->page($products->orderBy('name')->orderBy('id'), $page,
            fn ($sku) => ['id' => (int) $sku->id, 'label' => $this->label($sku->name), 'sku' => (string) $sku->sku]);
    }

    private function page(Builder $query, int $page, callable $project): array
    {
        $page = max(1, min(self::PAGE_LIMIT, $page));
        $rows = $query->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)->get();

        return ['items' => $rows->take(self::PAGE_SIZE)->map($project)->values()->all(), 'page' => $page,
            'has_more' => $page < self::PAGE_LIMIT && $rows->count() > self::PAGE_SIZE];
    }

    private function emptyPage(int $page): array
    {
        return ['items' => [], 'page' => max(1, min(self::PAGE_LIMIT, $page)), 'has_more' => false];
    }

    private function label(string $text): string
    {
        return mb_substr($text, 0, 100);
    }
}
