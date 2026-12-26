<?php

namespace App\Observers;

use App\Models\Page\SiteDocument;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Не разрешаем менять или удалять медиа утверждённой редакции через общий загрузчик. */
class SiteDocumentMediaObserver
{
    public function creating(Media $media): void { $this->assertMutable($media); }
    public function updating(Media $media): void { $this->assertMutable($media); }
    public function deleting(Media $media): void { $this->assertMutable($media); }

    private function assertMutable(Media $media): void
    {
        $type = (new SiteDocument)->getMorphClass();
        $oldType = $media->getRawOriginal('model_type');
        if ($media->model_type !== $type && $oldType !== $type) {
            return;
        }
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
