<?php

namespace App\Models\Page;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Документ компании. Каждая утверждённая редакция — отдельная неизменяемая запись. */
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

    public const KINDS = [
        'general' => 'Общий документ', 'offer' => 'Публичная оферта',
        'privacy' => 'Политика персональных данных', 'personal_data_consent' => 'Согласие на обработку ПД',
        'marketing_consent' => 'Согласие на рекламу', 'cookies' => 'Правила cookie',
        'claims' => 'Порядок претензий', 'declaration' => 'Декларация соответствия',
        'certificate' => 'Сертификат соответствия',
    ];

    public const LEGAL_KINDS = ['offer', 'privacy', 'personal_data_consent', 'marketing_consent', 'cookies', 'claims'];
    public const CONFORMITY_KINDS = ['declaration', 'certificate'];

    protected $fillable = [
        'document_category_id', 'title', 'sort_order', 'is_published', 'document_kind', 'body',
        'registration_number', 'registry_url', 'valid_from', 'valid_until', 'applicable_product_ids',
    ];

    protected $attributes = ['document_kind' => 'general', 'is_published' => false, 'sealed' => false];
    protected $casts = [
        'sort_order' => 'integer', 'is_published' => 'boolean', 'sealed' => 'boolean',
        'revision' => 'integer', 'published_at' => 'immutable_datetime', 'archived_at' => 'immutable_datetime',
        'organization_snapshot' => 'array', 'applicable_product_ids' => 'array',
        'valid_from' => 'immutable_date', 'valid_until' => 'immutable_date',
    ];

    private bool $lifecycleWrite = false;

    protected static function booted(): void
    {
        static::saving(function (self $document): void {
            // Also inspect persisted state: an edit form opened before publication
            // must not overwrite a document that has since become immutable.
            if ($document->exists && ! $document->lifecycleWrite
                && static::query()->whereKey($document->id)->where('sealed', true)->exists()
                && $document->isDirty()) {
                throw ValidationException::withMessages(['document' => 'Опубликованную редакцию нельзя изменять. Создайте новую редакцию.']);
            }
            if (! $document->lifecycleWrite && $document->isDirty('is_published')
                && $document->is_published && $document->document_kind !== 'general') {
                throw ValidationException::withMessages(['document' => 'Для публикации используйте отдельное подтверждение редакции.']);
            }
        });
        static::deleting(function (self $document): void {
            if ($document->sealed || static::query()->whereKey($document->id)->where('sealed', true)->exists()) {
                throw ValidationException::withMessages(['document' => 'Опубликованную редакцию нельзя удалить.']);
            }
        });
    }

    /** Only the approved publication service calls this method inside its transaction. */
    public function writeLifecycle(array $attributes): void
    {
        if ($this->sealed && array_diff(array_keys($attributes), ['is_published', 'current_key', 'archived_at'])) {
            throw ValidationException::withMessages(['document' => 'Содержимое опубликованной редакции неизменно.']);
        }
        $this->lifecycleWrite = true;
        try {
            $this->forceFill($attributes)->saveOrFail();
        } finally {
            $this->lifecycleWrite = false;
        }
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DocumentCategory::class, 'document_category_id');
    }

    public function predecessor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    public function isLegal(): bool
    {
        return in_array($this->document_kind, self::LEGAL_KINDS, true);
    }

    public function isConformity(): bool
    {
        return in_array($this->document_kind, self::CONFORMITY_KINDS, true);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('file')->useDisk('local')
            ->acceptsMimeTypes(self::MIME_TYPES)->singleFile();
    }

    public function file(): ?Media
    {
        if ($this->sealed_media_id !== null) {
            return $this->getMedia('file')->firstWhere('id', $this->sealed_media_id);
        }
        return $this->getFirstMedia('file');
    }

    public function canPreview(): bool
    {
        return in_array($this->file()?->mime_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);
    }
}
