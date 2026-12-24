<?php

namespace App\Filament\Resources\PrivatePriceLinks\Pages;

use App\Filament\Resources\Pages\EditRecord;
use App\Filament\Resources\PrivatePriceLinks\PrivatePriceLinkResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditPrivatePriceLink extends EditRecord
{
    protected static string $resource = PrivatePriceLinkResource::class;

    protected bool $rotateLinkOnSave = false;

    public function saveAndRotateLink(): void
    {
        $this->rotateLinkOnSave = true;
        try {
            $this->saveAndStay();
        } finally {
            $this->rotateLinkOnSave = false;
        }
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $this->rotateLinkOnSave) {
            return parent::handleRecordUpdate($record, $data);
        }

        return DB::transaction(function () use ($record, $data): Model {
            $updated = parent::handleRecordUpdate($record, $data);
            $updated->rotateToken();

            return $updated;
        });
    }
}
