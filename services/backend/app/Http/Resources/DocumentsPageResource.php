<?php

namespace App\Http\Resources;

use App\Services\Seo\SeoApiTransformer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentsPageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'hero_title' => $this->hero_title,
            'hero_description' => $this->hero_description,
            'info_title' => $this->info_title,
            'info_text' => $this->info_text,
            'help_title' => $this->help_title,
            'help_text' => $this->help_text,
            'help_link_label' => $this->help_link_label,
            'email' => $this->email,
            'phone' => $this->phone,
            'seo' => SeoApiTransformer::forModel($this->resource),
        ];
    }
}
