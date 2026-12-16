<?php

namespace App\Http\Resources;

use App\Services\Seo\SeoApiTransformer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class CategoryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Получаем медиа из коллекции 'image' или 'images' (для обратной совместимости)
        $media = $this->getFirstMedia('image') ?: $this->getFirstMedia('images');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug ?? \Str::slug($this->name),
            'description' => $this->description,
            'description_text' => $this->htmlDescriptionText($this->description),
            'popular_title' => $this->popular_title,
            'regional' => app(\App\Services\Product\CategoryRegionalText::class)->render($this->resource, $request),
            'image' => $media ? $media->getUrl() : null,
            'image_thumb' => $media ? $media->getUrl('thumb') : null,
            'image_hd' => $media ? $media->getUrl('hd') : null,
            'image_fullhd' => $media ? $media->getUrl('fullhd') : null,
            'icon' => $this->icon,
            'seo' => SeoApiTransformer::forModel($this->resource),
            'products_count' => array_key_exists('products_count', $this->getAttributes())
                ? (int) $this->getAttributes()['products_count']
                : 0,
            'parent_id' => $this->parent_id,
            'children' => CategoryResource::collection($this->whenLoaded('children')),
            'parent' => new CategoryResource($this->whenLoaded('parent')),
            'full_path' => $this->full_path,
            'full_path_array' => $this->when(property_exists($this->resource, 'full_path_array'), fn() => $this->full_path_array),
        ];
    }
    /** Keep the existing description contract; provide display text for rich HTML. */
    private function htmlDescriptionText(?string $description): ?string
    {
        if ($description === null || $description === strip_tags($description)) {
            return null;
        }

        $html = Str::sanitizeHtml($description);
        $html = preg_replace('~<br\b[^>]*>|</(?:p|div|li|h[1-6])\s*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\n[\h\n]+/u', "\n", $text) ?? $text);
    }
}
