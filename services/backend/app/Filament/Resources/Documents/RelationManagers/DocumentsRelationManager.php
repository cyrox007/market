<?php

namespace App\Filament\Resources\Documents\RelationManagers;

use App\Models\Page\SiteDocument;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Schemas\Components\Utilities\Get;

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
            Toggle::make('is_published')->label('Опубликован')->default(false)->live(),
            SpatieMediaLibraryFileUpload::make('file')
                ->label('Файл')->collection('file')->disk('local')->visibility('private')
                ->acceptedFileTypes(SiteDocument::MIME_TYPES)->maxSize(10240)
                ->required(fn (Get $get): bool => (bool) $get('is_published'))
                ->helperText('До 10 МБ. Для публикации требуется файл.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn ($query) => $query->with('media'))
            ->columns([
                TextColumn::make('title')->label('Название')->searchable(),
                TextColumn::make('file_name')->label('Файл')->state(fn (SiteDocument $record) => $record->file()?->file_name ?? 'Не загружен'),
                TextColumn::make('sort_order')->label('Порядок')->sortable(),
                IconColumn::make('is_published')->label('Опубликован')->boolean(),
            ])->defaultSort('sort_order')
            ->headerActions([CreateAction::make()->label('Добавить документ')])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
