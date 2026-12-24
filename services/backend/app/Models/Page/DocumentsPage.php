<?php

namespace App\Models\Page;

use App\Models\Traits\SEO\MetaUniversalSEO;
use Illuminate\Database\Eloquent\Model;
use RalphJSmit\Laravel\SEO\Support\HasSEO;

class DocumentsPage extends Model
{
    use HasSEO, MetaUniversalSEO;

    protected $fillable = [
        'hero_title', 'hero_description', 'info_title', 'info_text',
        'help_title', 'help_text', 'help_link_label', 'email', 'phone',
    ];

    public static function current(): self
    {
        return static::findOrFail(1);
    }

    public function getFullPathAttribute(): string
    {
        return '/documents';
    }

    protected function generateSeoTitle(): string
    {
        return $this->hero_title.$this->getSeoSiteSuffix();
    }

    protected function generateSeoDescription(): string
    {
        return $this->hero_description ?: 'Документы интернет-магазина Светофор-Мебель.';
    }
}
