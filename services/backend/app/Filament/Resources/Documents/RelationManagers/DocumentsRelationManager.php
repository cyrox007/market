<?php

namespace App\Filament\Resources\Documents\RelationManagers;

use App\Models\Page\SiteDocument;
use App\Models\Product\Product;
use App\Services\Documents\DocumentRevisions;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';
    protected static ?string $title = 'Документы';
    protected static ?string $recordTitleAttribute = 'title';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Название на сайте')->required()->maxLength(255),
            TextInput::make('sort_order')->label('Порядок')->integer()->minValue(0)->required()->default(0),
            Select::make('document_kind')->label('Вид документа')->options(SiteDocument::KINDS)->default('general')->required()->live(),
            Textarea::make('body')->label('Согласованный текст юридической редакции')->rows(14)->maxLength(200000)
                ->visible(fn (Get $get): bool => in_array($get('document_kind'), SiteDocument::LEGAL_KINDS, true))
                ->helperText('Обычный текст, без HTML. Сохранение создаёт черновик; отдельное подтверждение публикации обязательно.'),
            TextInput::make('registration_number')->label('Номер сертификата / декларации')->maxLength(120)
                ->visible(fn (Get $get): bool => in_array($get('document_kind'), SiteDocument::CONFORMITY_KINDS, true)),
            TextInput::make('registry_url')->label('Ссылка на конкретную запись реестра')->url()->maxLength(1024)
                ->visible(fn (Get $get): bool => in_array($get('document_kind'), SiteDocument::CONFORMITY_KINDS, true)),
            DatePicker::make('valid_from')->label('Дата начала действия')->native(false)
                ->visible(fn (Get $get): bool => in_array($get('document_kind'), SiteDocument::CONFORMITY_KINDS, true)),
            DatePicker::make('valid_until')->label('Дата окончания действия')->native(false)
                ->visible(fn (Get $get): bool => in_array($get('document_kind'), SiteDocument::CONFORMITY_KINDS, true)),
            Select::make('applicable_product_ids')->label('Конкретные товары / предложения, на которые распространяется документ')
                ->multiple()->searchable()->maxItems(200)
                ->getSearchResultsUsing(fn (string $search): array => Product::query()->where(fn ($query) =>
                    $query->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%'))
                    ->limit(50)->get()->mapWithKeys(fn (Product $product) => [$product->id => $product->name.' — '.$product->sku.' (#'.$product->id.')'])->all())
                ->getOptionLabelsUsing(fn (array $values): array => Product::query()->whereIn('id', $values)->get()
                    ->mapWithKeys(fn (Product $product) => [$product->id => $product->name.' — '.$product->sku.' (#'.$product->id.')'])->all())
                ->visible(fn (Get $get): bool => in_array($get('document_kind'), SiteDocument::CONFORMITY_KINDS, true)),
            SpatieMediaLibraryFileUpload::make('file')->label('Файл')->collection('file')->disk('local')->visibility('private')
                ->acceptedFileTypes(SiteDocument::MIME_TYPES)->maxSize(10240)
                ->helperText('До 10 МБ. Опубликованный файл нельзя заменять; загрузите файл в новую редакцию.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('media'))
            ->columns([
                TextColumn::make('title')->label('Название')->searchable(),
                TextColumn::make('revision')->label('Редакция')->placeholder('—'),
                TextColumn::make('file_name')->label('Файл')->state(fn (SiteDocument $record) => $record->file()?->file_name ?? 'Не загружен'),
                TextColumn::make('published_at')->label('Дата публикации')->dateTime()->placeholder('—'),
                TextColumn::make('state')->label('Статус')->state(fn (SiteDocument $record) => match (true) {
                    $record->is_published && $record->archived_at !== null => 'Архив',
                    $record->is_published => 'Опубликован',
                    $record->sealed => 'Снят с публикации',
                    default => 'Черновик',
                })->badge(),
                TextColumn::make('sort_order')->label('Порядок')->sortable(),
            ])->defaultSort('sort_order')
            ->headerActions([CreateAction::make()->label('Добавить черновик')->databaseTransaction()->mutateFormDataUsing(fn (array $data): array => [...$data, 'is_published' => false])])
            ->recordActions([
                EditAction::make()->visible(fn (SiteDocument $record): bool => ! $record->sealed && ! $record->is_published)
                    ->databaseTransaction()
                    // Filament's before hook runs before saving media relationships.
                    ->before(fn (SiteDocument $record) => SiteDocument::requireDraft(DocumentRevisions::lockRevision($record->id))),
                DeleteAction::make()->databaseTransaction()->visible(fn (SiteDocument $record): bool => ! $record->sealed && ! $record->is_published),
                Action::make('publishRevision')->label('Подтвердить публикацию')->requiresConfirmation()
                    ->modalDescription('Подтверждаю, что содержание и реквизиты проверены и согласованы. После публикации текст и файл нельзя изменять; предыдущая версия останется в архиве. Публикация юридического файла не переключает текущий договор оформления заказа.')
                    ->visible(fn (SiteDocument $record): bool => ! $record->sealed && ! $record->is_published)
                    ->action(function (SiteDocument $record, DocumentRevisions $revisions): void {
                        $revisions->publish($record, auth()->user());
                        Notification::make()->title('Редакция опубликована')->success()->send();
                    }),
                Action::make('newRevision')->label('Новая редакция')
                    ->visible(fn (SiteDocument $record): bool => $record->sealed)
                    ->action(function (SiteDocument $record, DocumentRevisions $revisions): void {
                        $revisions->draftFrom($record, auth()->user());
                        Notification::make()->title('Черновик новой редакции создан')->success()->send();
                    }),
                Action::make('withdrawRevision')->label('Снять с публикации')->requiresConfirmation()->color('danger')
                    ->modalDescription('Публичный доступ к этой редакции прекратится. Файл, редакция и доказательства принятия сохранятся.')
                    ->visible(fn (SiteDocument $record): bool => $record->sealed && $record->is_published)
                    ->action(fn (SiteDocument $record, DocumentRevisions $revisions) => $revisions->withdraw($record, auth()->user())),
            ]);
    }
}
