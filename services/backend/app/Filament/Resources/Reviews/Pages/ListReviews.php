<?php

namespace App\Filament\Resources\Reviews\Pages;

use App\Filament\Resources\Reviews\ReviewResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListReviews extends ListRecords
{
    protected static string $resource = ReviewResource::class;

    protected function resolveTableRecord(?string $key): Model | array | null
    {
        if ($key === null || ! preg_match('/^[1-9][0-9]*$/D', $key)) {
            return null;
        }

        $record = parent::resolveTableRecord($key);

        return $record instanceof Model && (string) $record->getKey() === $key ? $record : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label(__('filament/admin_sv/list_reviews.добавитьотзыв')),
        ];
    }
    public function getTitle(): string
    {
        return __('filament/admin_sv/list_reviews.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('filament/admin_sv/list_reviews.title');
    }

}
