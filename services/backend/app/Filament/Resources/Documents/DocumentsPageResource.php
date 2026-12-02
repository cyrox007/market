<?php

namespace App\Filament\Resources\Documents;

use App\Filament\Resources\Documents\Pages\EditDocumentsPage;
use App\Filament\Resources\Documents\Pages\ListDocumentsPages;
use App\Models\Page\DocumentsPage;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use RalphJSmit\Filament\SEO\SEO;
use UnitEnum;

class DocumentsPageResource extends Resource
{
    protected static ?string $model = DocumentsPage::class;
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;
    protected static string|UnitEnum|null $navigationGroup = 'Контент';
    protected static ?string $navigationLabel = 'Страница «Документы»';
    protected static ?string $modelLabel = 'Настройки страницы документов';
    protected static ?string $pluralModelLabel = 'Настройки страницы документов';
    protected static ?int $navigationSort = 31;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Заголовок страницы')->schema([
                TextInput::make('hero_title')->label('Заголовок')->required()->maxLength(255),
                Textarea::make('hero_description')->label('Подзаголовок')->maxLength(2000),
            ]),
            Section::make('Важная информация')->schema([
                TextInput::make('info_title')->label('Заголовок')->maxLength(255),
                Textarea::make('info_text')->label('Текст')->rows(4)->maxLength(5000),
            ]),
            Section::make('Помощь и контакты')->schema([
                TextInput::make('help_title')->label('Заголовок блока помощи')->maxLength(255),
                Textarea::make('help_text')->label('Текст блока помощи')->maxLength(2000),
                TextInput::make('help_link_label')->label('Текст ссылки на контакты')->maxLength(255),
                TextInput::make('email')->label('Email для документов')->email()->maxLength(255),
                TextInput::make('phone')->label('Телефон')->tel()->maxLength(50)
                    ->regex('/^[+0-9() .-]+$/'),
            ])->description('Пустые контактные поля не показываются на сайте.'),
            Section::make('SEO настройки')->schema([SEO::make()])->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('hero_title')->label('Страница')])
            ->recordActions([EditAction::make()]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDocumentsPages::route('/'),
            'edit' => EditDocumentsPage::route('/{record}/edit'),
        ];
    }
}
