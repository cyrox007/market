<?php

namespace App\Filament\Resources\OzonSelectedReviews;

use App\Filament\Resources\OzonSelectedReviews\Pages\ListOzonSelectedReviews;
use App\Models\Product\OzonSelectedReview;
use App\Services\Catalog\Transfer\OzonSelectedReviewModeration;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

final class OzonSelectedReviewResource extends Resource
{
    protected static ?string $model = OzonSelectedReview::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static string|UnitEnum|null $navigationGroup = 'Контент';

    protected static ?int $navigationSort = 91;

    protected static ?string $navigationLabel = 'Импортированные отзывы';

    protected static ?string $pluralModelLabel = 'Импортированные отзывы';

    protected static ?string $modelLabel = 'Оценка Ozon';

    /** Imported records are managed from the existing Reviews entry. */
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('product'))
            ->columns([
                TextColumn::make('id')->sortable(),
                TextColumn::make('article')->label('Артикул')->searchable(),
                TextColumn::make('ozon_sku')->label('SKU Ozon')->searchable(),
                TextColumn::make('product.name')->label('Товар')->searchable()->wrap(),
                TextColumn::make('source_published_at')->label('Дата источника')->sortable(),
                TextColumn::make('rating')->label('Оценка'),
                TextColumn::make('comment')->label('Текст источника')->wrap()->placeholder('Только оценка'),
                IconColumn::make('approved_at')->label('Опубликован')->boolean(),
                TextColumn::make('rights_reference')->label('Основание')->limit(100)->wrap()->tooltip(fn ($record) => $record->rights_reference),
            ])
            ->defaultSort('id')
            ->filters([
                TernaryFilter::make('approved_at')->label('Опубликован')->nullable(),
                TernaryFilter::make('has_text')->label('С текстом'),
            ])
            ->toolbarActions([
                BulkAction::make('approve_selected')
                    ->label('Одобрить выбранные')
                    ->visible(fn (): bool => auth()->user()?->can('update reviews') ?? false)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Collection $records): string => 'Выбрано '.$records->count().' записей. Подтвердите право публикации каждой записи в этой подборке, включая проверку публичности источника и отсутствия личных сведений.')
                    ->schema([
                        Textarea::make('rights_reference')->label('Общее документированное основание права')->required()->maxLength(2000),
                        Checkbox::make('confirmed')->label('Проверил все выбранные записи и их право внешней публикации')->rules(['accepted'])->required(),
                    ])
                    ->action(function (Collection $records, array $data): void {
                        foreach ($records as $record) {
                            Gate::authorize('update', $record);
                        }
                        if (! ($data['confirmed'] ?? false)) {
                            throw ValidationException::withMessages(['confirmed' => 'Необходимо подтверждение.']);
                        }
                        try {
                            $count = app(OzonSelectedReviewModeration::class)->approve($records->modelKeys(), (string) ($data['rights_reference'] ?? ''));
                        } catch (\DomainException $error) {
                            Notification::make()->title($error->getMessage())->danger()->send();

                            return;
                        }
                        Notification::make()->title('Одобрено: '.$count)->success()->send();
                    })->deselectRecordsAfterCompletion(),
            ])
            ->recordActions([
                Action::make('withdraw')
                    ->label('Снять публикацию')
                    ->visible(fn (OzonSelectedReview $record): bool => $record->approved_at !== null && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->action(function (OzonSelectedReview $record): void {
                        Gate::authorize('update', $record);
                        app(OzonSelectedReviewModeration::class)->withdraw($record->id);
                        Notification::make()->title('Публикация снята')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListOzonSelectedReviews::route('/')];
    }
}
