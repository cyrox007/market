<?php

namespace App\Filament\Resources\OzonSelectedReviews\Pages;

use App\Filament\Resources\OzonSelectedReviews\OzonSelectedReviewResource;
use App\Filament\Resources\Reviews\ReviewResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

final class ListOzonSelectedReviews extends ListRecords
{
    protected static string $resource = OzonSelectedReviewResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('storeReviews')
                ->label('К списку отзывов')
                ->visible(fn (): bool => ReviewResource::canViewAny())
                ->url(fn (): string => ReviewResource::getUrl('index')),
        ];
    }
}
