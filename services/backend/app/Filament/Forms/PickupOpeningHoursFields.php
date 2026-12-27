<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Utilities\Get;

/** Same structured weekly schedule editor for store and warehouse. */
final class PickupOpeningHoursFields
{
    public static function schedule(string $name, string $label): ViewField
    {
        return ViewField::make($name)->label($label)->columnSpanFull()
            ->view('filament.forms.weekly-opening-hours')
            ->rule(fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $name): void {
                if ($value !== null && ! is_array($value)) {
                    $fail('Укажите график по дням недели.');
                    return;
                }
                $timezone = $get($name === 'opening_hours' ? 'timezone' : 'pickup_timezone') ?: 'Europe/Moscow';
                try {
                    app(\App\Services\Shipping\StoreOpeningHours::class)->validate($value, $timezone);
                } catch (\Illuminate\Validation\ValidationException $error) {
                    $fail(implode(' ', \Illuminate\Support\Arr::flatten($error->errors())));
                }
            })
            ->helperText('Не задано — график этого дня неизвестен. Изменения вступят в силу только после сохранения.');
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
