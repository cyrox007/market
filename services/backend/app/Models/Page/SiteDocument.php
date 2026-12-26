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

    /** Shared category → revision lock. A transaction must span the entire mutation. */
    public static function lockRevision(int $id, ?string $connectionName = null, ?int $newCategory = null): self
    {
        $query = static::on($connectionName);
        if ($query->getConnection()->transactionLevel() === 0) {
            throw new \LogicException('A document revision lock requires an active transaction.');
        }
        $candidate = $query->findOrFail($id);
        $categories = array_unique(array_filter([$candidate->document_category_id, $newCategory]));
        sort($categories, SORT_NUMERIC);
        foreach ($categories as $category) {
            DocumentCategory::on($connectionName)->lockForUpdate()->findOrFail($category);
        }
        $locked = static::on($connectionName)->lockForUpdate()->findOrFail($id);
        if ($candidate->document_category_id !== $locked->document_category_id) {
            throw ValidationException::withMessages(['document' => 'Раздел документа изменён. Повторите операцию.']);
        }
        return $locked;
    }

    public static function requireDraft(self $locked): void
    {
        if ($locked->sealed || $locked->is_published) {
            throw ValidationException::withMessages(['document' => 'Опубликованную редакцию нельзя изменять. Создайте новую редакцию.']);
        }
    }

    /** Ordinary ORM writes, including stale instances, share publication's row lock. */
    public function save(array $options = [])
    {
        if (! $this->lifecycleWrite && $this->isDirty('is_published')
            && $this->is_published && $this->document_kind !== 'general') {
            throw ValidationException::withMessages(['document' => 'Для публикации используйте отдельное подтверждение редакции.']);
        }
        if (! $this->exists) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options) {
            $id = (int) $this->getRawOriginal($this->getKeyName());
            // Lifecycle service already owns its category/row locks, including
            // previous revisions selected across categories. Do not acquire a
            // second category lock after a previous revision row is locked.
            $row = $this->lifecycleWrite
                ? static::on($this->getConnectionName())->lockForUpdate()->findOrFail($id)
                : static::lockRevision($id, $this->getConnectionName(),
                    $this->isDirty('document_category_id') ? (int) $this->document_category_id : null);
            if ($row->sealed) {
                // The in-memory model can still look like a draft after another
                // transaction publishes it. Use the authoritative locked row.
                if (! $this->lifecycleWrite && $this->isDirty()) {
                    static::requireDraft($row);
                }
                if ($this->lifecycleWrite && array_diff(array_keys($this->getDirty()), ['is_published', 'current_key', 'archived_at'])) {
                    throw ValidationException::withMessages(['document' => 'Содержимое опубликованной редакции неизменно.']);
                }
            }
            return parent::save($options);
        });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }
        return $this->getConnection()->transaction(function () {
            $row = static::lockRevision((int) $this->getRawOriginal($this->getKeyName()), $this->getConnectionName());
            if ($row->sealed) {
                throw ValidationException::withMessages(['document' => 'Опубликованную редакцию нельзя удалить.']);
            }
            return parent::delete();
        });
    }

    /** Only the approved publication service calls this method inside its transaction. */
    public function writeLifecycle(array $attributes): void
    {
        if ($this->getConnection()->transactionLevel() === 0) {
            throw new \LogicException('A lifecycle mutation requires an active publication transaction.');
        }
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
