<?php

namespace App\Filament\Resources\Orders\RelationManagers;

use App\Models\Payment\FiscalReceipt;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class FiscalReceiptsRelationManager extends RelationManager
{
    protected static string $relationship = 'fiscalReceipts';
    protected static ?string $title = 'Кассовые чеки';

    public function table(Table $table): Table
    {
        return $table->columns(self::receiptColumns())->defaultSort('id', 'desc');
    }

    public static function receiptColumns(): array
    {
        return [
            TextColumn::make('operation')->label('Операция')->searchable(),
            TextColumn::make('kind')->label('Тип')->formatStateUsing(fn (string $state, FiscalReceipt $record) => match ($state) {
                'prepayment' => in_array(7, $record->payload['methods'] ?? [], true) ? 'Оплата после передачи' : 'Предоплата',
                'settlement' => 'Окончательный расчёт',
                'refund' => 'Возврат',
            }),
            TextColumn::make('provider')->label('Касса')->formatStateUsing(fn (string $state) => $state === 'ferma' ? 'Ferma' : 'Сбербанк'),
            TextColumn::make('amount_minor')->label('Сумма')->money('RUB', divideBy: 100),
            TextColumn::make('state')->label('Состояние')->badge()->formatStateUsing(fn (string $state) => match ($state) {
                'queued' => 'В очереди',
                'checking' => 'Ожидается подтверждение',
                'issued' => 'Сформирован',
                'review' => 'Требуется проверка',
                'external' => 'В зоне ответственности банка',
                'superseded' => 'Есть новая попытка',
            }),
            TextColumn::make('issued_at')->label('Дата формирования')->dateTime('d.m.Y H:i'),
            TextColumn::make('receipt_url')->label('Электронный чек')
                ->formatStateUsing(fn () => 'Открыть')->url(fn (FiscalReceipt $record) => $record->receipt_url, true),
            TextColumn::make('reason')->label('Причина')->formatStateUsing(fn (string $state) => __("fiscalization.$state", [], 'ru'))->wrap(),
        ];
    }
}
