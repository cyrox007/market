<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;

/** Same structured weekly schedule editor for store and warehouse. */
final class PickupOpeningHoursFields
{
    public static function schedule(string $name, string $label): Repeater
    {
        return Repeater::make($name)->label($label)->collapsed()->columnSpanFull()->defaultItems(0)->maxItems(7)
            ->schema([
                Select::make('day')->label('День')->options([1 => 'Понедельник', 2 => 'Вторник', 3 => 'Среда', 4 => 'Четверг', 5 => 'Пятница', 6 => 'Суббота', 7 => 'Воскресенье'])->required(),
                Toggle::make('is_closed')->label('Выходной')->default(false),
                self::intervals(),
            ])->columns(2)->helperText('1 — понедельник, 7 — воскресенье. Неуказанный день неизвестен, а не выходной.');
    }
    public static function exceptions(string $name): Repeater
    {
        return Repeater::make($name)->label('Праздничные и особые дни')->collapsed()->columnSpanFull()
            ->defaultItems(0)->maxItems(366)->schema([
                DatePicker::make('date')->label('Дата')->format('Y-m-d')->displayFormat('d.m.Y')->required(),
                Toggle::make('is_closed')->label('Закрыто')->default(false),
                self::intervals(),
            ])->columns(2)->helperText('Конкретная дата заменяет обычный график. Для закрытого дня не добавляйте интервалы.');
    }

    private static function intervals(): Repeater
    {
        return Repeater::make('intervals')->label('Часы работы, включая перерывы')->defaultItems(0)->maxItems(5)->schema([
            TextInput::make('opens')->label('Открытие')->placeholder('09:00')->required()->rules(['date_format:H:i']),
            TextInput::make('closes')->label('Закрытие')->placeholder('18:00')->required()->rules(['date_format:H:i']),
        ])->columns(2)->columnSpanFull();
    }
}
