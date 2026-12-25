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
        if ($media->model_type === (new SiteDocument)->getMorphClass()
            && SiteDocument::query()->whereKey($media->model_id)->where('sealed', true)->exists()) {
            throw ValidationException::withMessages(['document' => 'Файл утверждённой редакции нельзя заменять или удалять.']);
        }
    }
}
