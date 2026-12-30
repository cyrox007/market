<?php

namespace App\Filament\Resources\Reviews\Tables;

use Illuminate\Database\Eloquent\Model;

/** Both unified tables resolve the exact canonical DOM key through their own query. */
trait ResolvesReviewListRecords
{
    protected function resolveTableRecord(?string $key): Model | array | null
    {
        if ($key === null || ! preg_match('/^[1-9][0-9]*$/D', $key)) {
            return null;
        }

        $record = parent::resolveTableRecord($key);

        return $record instanceof ReviewListEntry && (string) $record->getKey() === $key ? $record : null;
    }
}
