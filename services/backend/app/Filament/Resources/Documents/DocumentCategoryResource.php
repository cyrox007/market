<?php

namespace App\Filament\Resources\Documents;

use App\Filament\Resources\Documents\Pages\CreateDocumentCategory;
use App\Filament\Resources\Documents\Pages\EditDocumentCategory;
use App\Filament\Resources\Documents\Pages\ListDocumentCategories;
use App\Filament\Resources\Documents\RelationManagers\DocumentsRelationManager;
use App\Models\Page\DocumentCategory;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class DocumentCategoryResource extends Resource
{
    protected static ?string $model = DocumentCategory::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;
    protected static string|UnitEnum|null $navigationGroup = 'Контент';
    protected static ?string $navigationLabel = 'Разделы документов';
    protected static ?string $modelLabel = 'Раздел документов';
    protected static ?string $pluralModelLabel = 'Разделы документов';
    protected static ?int $navigationSort = 32;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label('Название раздела')->required()->maxLength(255),
            Select::make('icon')->label('Иконка')->options(DocumentCategory::ICONS)->required()->default('file-text'),
            Select::make('color')->label('Цвет')->options(DocumentCategory::COLORS)->required()->default('red'),
            TextInput::make('sort_order')->label('Порядок')->integer()->minValue(0)->required()->default(0),
            Toggle::make('is_published')->label('Опубликован')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('Название')->searchable(),
            TextColumn::make('documents_count')->counts('documents')->label('Документов'),
            TextColumn::make('sort_order')->label('Порядок')->sortable(),
            IconColumn::make('is_published')->label('Опубликован')->boolean(),
        ])->defaultSort('sort_order')->recordActions([
            EditAction::make(),
            DeleteAction::make()->visible(fn (DocumentCategory $record): bool => ! $record->documents()->exists()),
        ]);
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDocumentCategories::route('/'),
            'create' => CreateDocumentCategory::route('/create'),
            'edit' => EditDocumentCategory::route('/{record}/edit'),
        ];
    }
}
