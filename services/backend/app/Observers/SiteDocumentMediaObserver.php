<?php

namespace App\Observers;

use App\Models\Page\SiteDocument;
use App\Services\Documents\DocumentMediaPathGenerator;
use App\Services\Documents\DocumentMediaTransactions;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaCollections\Models\Observers\MediaObserver;

/** Preserve the standard Spatie observer for every non-document media model. */
class SiteDocumentMediaObserver extends MediaObserver
{
    public function creating(Media $media): void
    {
        if ($this->isDocument($media)) {
            $this->assertMutable($media);
            $media->setCustomProperty(DocumentMediaPathGenerator::STORAGE_KEY, bin2hex(random_bytes(16)));
        }
        parent::creating($media);
    }

    public function created(Media $media): void
    {
        if ($this->isDocument($media)) { app(DocumentMediaTransactions::class)->created($media); }
    }

    public function updating(Media $media): void
    {
        if ($this->isDocument($media)) {
            $this->assertMutable($media);
            // An editor replaces a file with a new row; never rename or move
            // the existing bytes in place before its transaction commits.
            if ($media->isDirty(['file_name', 'disk', 'conversions_disk', 'collection_name'])
                || $media->getCustomProperty(DocumentMediaPathGenerator::STORAGE_KEY)
                    !== data_get($media->getOriginal('custom_properties'), DocumentMediaPathGenerator::STORAGE_KEY)) {
                throw ValidationException::withMessages(['document' => 'Замените файл новой загрузкой, не перемещая исходный файл.']);
            }
        }
        parent::updating($media);
    }

    public function deleting(Media $media): void
    {
        if ($this->isDocument($media)) { $this->assertMutable($media); }
    }

    public function deleted(Media $media): void
    {
        if ($this->isDocument($media)) {
            app(DocumentMediaTransactions::class)->deleted($media);
            return;
        }
        parent::deleted($media);
    }

    private function isDocument(Media $media): bool
    {
        $type = (new SiteDocument)->getMorphClass();
        return $media->model_type === $type || $media->getRawOriginal('model_type') === $type;
    }

    private function assertMutable(Media $media): void
    {
        if ($media->exists && $media->isDirty(['model_type', 'model_id'])) {
            throw ValidationException::withMessages(['document' => 'Нельзя переносить файл редакции к другой записи.']);
        }
        // The editor transaction covers both metadata and filesystem operations.
        // A naked general uploader must fail closed; an event-scoped lock would
        // otherwise be released before its INSERT / DELETE / file operation.
        if ($media->getConnection()->transactionLevel() === 0) {
            throw ValidationException::withMessages(['document' => 'Изменение файла редакции требует транзакции черновика.']);
        }
        $row = SiteDocument::lockRevision((int) $media->model_id, $media->getConnectionName());
        if ($row->sealed) {
            throw ValidationException::withMessages(['document' => 'Файл утверждённой редакции нельзя заменять или удалять.']);
        }
    }
}
