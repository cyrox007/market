<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use App\Models\Payment\SberFiscalDocument;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Same order workspace; bank documents are read-only and distinct from local intents. */
final class SberFiscalDocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'sberFiscalDocuments';

    protected static ?string $title = 'Чеки Сбербанка';

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('receipt_type')->label('Вид'),
            TextColumn::make('issued_at_local')->label('Дата по данным кассы'),
            TextColumn::make('amount_minor')->label('Сумма')->money('RUB', divideBy: 100),
            TextColumn::make('receipt_number_in_shift')->label('№ чека'),
            TextColumn::make('shift_number')->label('Смена'),
            TextColumn::make('fiscal_storage_number')->label('ФН')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('fiscal_document_number')->label('ФД')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('fiscal_sign')->label('ФПД')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('cash_register_number')->label('РН ККТ')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('receipt_url')->label('Электронный чек')
                ->formatStateUsing(fn () => 'Открыть')->url(fn (SberFiscalDocument $record) => $record->receipt_url, true),
        ])->defaultSort('id', 'desc')->headerActions([])->recordActions([])->toolbarActions([]);
    }
}
