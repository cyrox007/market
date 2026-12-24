<?php

namespace App\Models\Page;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Публичный документ компании, не связанный с карточкой товара. */
class SiteDocument extends Model implements HasMedia
{
    use InteractsWithMedia;

    public const MIME_TYPES = [
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'image/jpeg', 'image/png', 'image/webp',
    ];

    protected $fillable = ['document_category_id', 'title', 'sort_order', 'is_published'];

    protected $casts = ['sort_order' => 'integer', 'is_published' => 'boolean'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id');
    }

    public function registerMediaCollections(): void
    {
        // Файлы выдаются только контроллером, проверяющим публикацию документа и раздела.
        $this->addMediaCollection('file')->useDisk('local')
            ->acceptsMimeTypes(self::MIME_TYPES)->singleFile();
    }

    public function file(): ?Media
    {
        return $this->getFirstMedia('file');
    }

    public function canPreview(): bool
    {
        return in_array($this->file()?->mime_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);
    }
}
