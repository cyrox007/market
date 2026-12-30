<?php

namespace App\Filament\Resources\Reviews\Tables;

use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Reviews\ReviewResource;
use App\Models\Product\OzonSelectedReview;
use App\Models\Product\Review;
use App\Services\Catalog\Transfer\OzonSelectedReviewModeration;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReviewsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->query(fn () => ReviewListEntry::listing())
            ->recordUrl(fn () => null)
            ->columns([
                TextColumn::make('product.name')
                    ->label(__('filament/admin_sv/review_resource.product.name'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn (ReviewListEntry $record): string => $record->product?->sku ?? '—')
                    ->url(fn (ReviewListEntry $record): ?string => $record->product ? ProductResource::getUrl('view', ['record' => $record->product]) : null)
                    ->color('primary')
                    ->default('Товар удален'),
                TextColumn::make('source')
                    ->label('Источник')
                    ->formatStateUsing(fn (string $state): string => $state === 'ozon' ? 'Ozon' : 'Сайт')
                    ->sortable(),
                TextColumn::make('name')
                    ->label(__('filament/admin_sv/review_resource.name'))
                    ->searchable()
                    ->sortable()
                    ->placeholder('—')
                    ->description(fn (ReviewListEntry $record): ?string => $record->email),
                TextColumn::make('article')->label('Артикул источника')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ozon_sku')->label('SKU Ozon')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('rating')
                    ->label(__('filament/admin_sv/review_resource.rating'))
                    ->badge()
                    ->color(fn (int $state): string => match ($state) {
                        4, 5 => 'success', 3 => 'warning', 1, 2 => 'danger', default => 'gray',
                    })
                    ->formatStateUsing(fn (int $state): string => str_repeat('★', max(0, min(5, $state))).str_repeat('☆', 5 - max(0, min(5, $state))).' '.$state)
                    ->sortable()
                    ->alignCenter(),
                TextColumn::make('comment')
                    ->label(__('filament/admin_sv/review_resource.comment'))
                    ->limit(80)
                    ->wrap()
                    ->placeholder('Только оценка')
                    ->tooltip(fn (ReviewListEntry $record): string => $record->comment)
                    ->searchable(),
                TextColumn::make('review_date')
                    ->label('Дата отзыва')
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(),
                IconColumn::make('is_approved')
                    ->label(__('filament/admin_sv/review_resource.is_approved'))
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-clock')
                    ->trueColor('success')
                    ->falseColor('warning')
                    ->sortable(),
                TextColumn::make('rights_reference')->label('Основание')->limit(100)->wrap()
                    ->tooltip(fn (ReviewListEntry $record): ?string => $record->rights_reference)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('source')
                    ->label('Источник')
                    ->options(fn (): array => Gate::allows('viewAny', OzonSelectedReview::class)
                        ? ['site' => 'Сайт', 'ozon' => 'Ozon'] : ['site' => 'Сайт']),
                SelectFilter::make('is_approved')
                    ->label('Статус модерации')
                    ->options([1 => 'Одобренные', 0 => 'Ожидают модерации']),
                SelectFilter::make('has_text')->label('С текстом')->options([1 => 'С текстом', 0 => 'Только оценка']),
                SelectFilter::make('rating')
                    ->label('Рейтинг')
                    ->options([5 => '5 звезд', 4 => '4 звезды', 3 => '3 звезды', 2 => '2 звезды', 1 => '1 звезда'])
                    ->multiple(),
            ])
            ->recordActions([
                Action::make('edit_native')
                    ->label('Редактировать')->icon('heroicon-o-pencil-square')
                    ->visible(fn (?ReviewListEntry $record): bool => self::canNative($record, 'update'))
                    ->url(fn (?ReviewListEntry $record): ?string => $record?->source === 'site'
                        ? ReviewResource::getUrl('edit', ['record' => $record->original_id]) : null),
                Action::make('approve')
                    ->label('Одобрить')->icon('heroicon-o-check-circle')->color('success')->requiresConfirmation()
                    ->visible(fn (?ReviewListEntry $record): bool => self::canNative($record, 'update') && ! $record->is_approved)
                    ->action(fn (ReviewListEntry $record) => self::changeNative(new Collection([$record]), 'approve')),
                Action::make('reject')
                    ->label('Отклонить')->icon('heroicon-o-x-circle')->color('danger')->requiresConfirmation()
                    ->visible(fn (?ReviewListEntry $record): bool => self::canNative($record, 'update') && $record->is_approved)
                    ->action(fn (ReviewListEntry $record) => self::changeNative(new Collection([$record]), 'reject')),
                Action::make('delete_native')
                    ->label('Удалить')->icon('heroicon-o-trash')->color('danger')->requiresConfirmation()
                    ->visible(fn (?ReviewListEntry $record): bool => self::canNative($record, 'delete'))
                    ->action(fn (ReviewListEntry $record) => self::changeNative(new Collection([$record]), 'delete')),
                Action::make('withdraw')
                    ->label('Снять публикацию')->requiresConfirmation()
                    ->visible(fn (?ReviewListEntry $record): bool => $record?->source === 'ozon'
                        && $record->is_approved && Gate::allows('viewAny', OzonSelectedReview::class)
                        && (auth()->user()?->can('update reviews') ?? false))
                    ->action(function (ReviewListEntry $record): void {
                        $imported = $record->imported();
                        Gate::authorize('update', $imported);
                        app(OzonSelectedReviewModeration::class)->withdraw($imported->id);
                        Notification::make()->title('Публикация снята')->success()->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::nativeBulk('approve', 'Одобрить отзывы сайта'),
                    self::nativeBulk('reject', 'Отклонить отзывы сайта'),
                    self::nativeBulk('delete', 'Удалить отзывы сайта'),
                    BulkAction::make('approve_selected')
                        ->label('Опубликовать отзывы Ozon')
                        ->visible(fn (): bool => Gate::allows('viewAny', OzonSelectedReview::class)
                            && (auth()->user()?->can('update reviews') ?? false))
                        ->requiresConfirmation()
                        ->modalDescription(fn (Collection $records): string => 'Выбрано '.$records->count().' записей. Выберите только Ozon. Подтвердите право публикации каждой записи, публичность источника и отсутствие личных сведений.')
                        ->schema([
                            Textarea::make('rights_reference')->label('Общее документированное основание права')->required()->maxLength(2000),
                            Checkbox::make('confirmed')->label('Проверил все выбранные записи и их право внешней публикации')->rules(['accepted'])->required(),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            if (! self::onlySource($records, 'ozon')) {
                                return;
                            }
                            $ids = [];
                            foreach ($records as $record) {
                                $imported = $record->imported();
                                Gate::authorize('update', $imported);
                                $ids[] = $imported->id;
                            }
                            if (! ($data['confirmed'] ?? false)) {
                                throw ValidationException::withMessages(['confirmed' => 'Необходимо подтверждение.']);
                            }
                            try {
                                $count = app(OzonSelectedReviewModeration::class)->approve($ids, (string) ($data['rights_reference'] ?? ''));
                            } catch (\DomainException $error) {
                                Notification::make()->title($error->getMessage())->danger()->send();

                                return;
                            }
                            Notification::make()->title('Одобрено: '.$count)->success()->send();
                        })->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('review_date', 'desc')
            ->emptyStateHeading('Нет отзывов')
            ->emptyStateIcon('heroicon-o-chat-bubble-left-right');
    }

    private static function canNative(?ReviewListEntry $record, string $ability): bool
    {
        return $record?->source === 'site' && (auth()->user()?->can($ability.' reviews') ?? false);
    }

    private static function onlySource(Collection $records, string $source): bool
    {
        if ($records->isNotEmpty() && $records->every(fn (ReviewListEntry $record): bool => $record->source === $source)) {
            return true;
        }
        Notification::make()->title('Выберите отзывы только одного соответствующего источника. Ничего не изменено.')->warning()->send();

        return false;
    }

    private static function nativeBulk(string $operation, string $label): BulkAction
    {
        return BulkAction::make($operation)->label($label)->requiresConfirmation()
            ->visible(fn (): bool => auth()->user()?->can(($operation === 'delete' ? 'delete' : 'update').' reviews') ?? false)
            ->action(fn (Collection $records) => self::changeNative($records, $operation))
            ->deselectRecordsAfterCompletion();
    }

    private static function changeNative(Collection $rows, string $operation): void
    {
        if (! self::onlySource($rows, 'site')) {
            return;
        }
        $records = $rows->map(fn (ReviewListEntry $row): Review => $row->native());
        foreach ($records as $record) {
            Gate::authorize($operation === 'delete' ? 'delete' : 'update', $record);
        }
        foreach ($records as $record) {
            if ($operation === 'delete') {
                $record->delete();
            } else {
                $record->update(['is_approved' => $operation === 'approve']);
            }
        }
        Notification::make()->title('Обработано отзывов: '.$records->count())->success()->send();
    }
}
