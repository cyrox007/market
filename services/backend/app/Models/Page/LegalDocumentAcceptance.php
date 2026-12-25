<?php

namespace App\Models\Page;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/** Факт точного явного акцепта: не является источником согласия сам по себе. */
class LegalDocumentAcceptance extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['accepted_at' => 'immutable_datetime'];

    protected static function booted(): void
    {
        $reject = static fn () => throw ValidationException::withMessages(['document' => 'Зафиксированную редакцию акцепта нельзя изменить или удалить.']);
        static::updating($reject);
        static::deleting($reject);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(SiteDocument::class, 'site_document_id');
    }
}
