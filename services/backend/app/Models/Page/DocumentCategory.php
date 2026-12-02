<?php

namespace App\Models\Page;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentCategory extends Model
{
    public const ICONS = [
        'file-text' => 'Документ',
        'award' => 'Сертификат',
        'shield-check' => 'Гарантия',
        'book-open' => 'Каталог',
        'wrench' => 'Инструкция',
        'file-chart-column' => 'Финансы',
    ];

    public const COLORS = ['red' => 'Красный', 'yellow' => 'Жёлтый', 'green' => 'Зелёный'];

    protected $fillable = ['title', 'icon', 'color', 'sort_order', 'is_published'];

    protected $casts = ['sort_order' => 'integer', 'is_published' => 'boolean'];

    public function documents(): HasMany
    {
        return $this->hasMany(SiteDocument::class);
    }
}
