<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

/** Единая форма тарифов для индивидуальных и общих профилей услуг. */
class DeliveryServiceTariffsField
{
    public static function make(): Section
    {
        return Section::make('Тарифы услуг')
                ->description('Новые тарифы заменяют прежние целиком: проверьте все услуги перед сохранением.')->schema([
                    Toggle::make('service_tariffs.requires_assembly')->label('Обязательная сборка')->default(false)->live()
                        ->helperText('Необязательно, по умолчанию выключено. Если включено, сборка добавляется к заказу даже без выбора покупателем; укажите её цену.'),
                    TextInput::make('service_tariffs.assembly_price')->label('Стоимость сборки')->numeric()->minValue(0)->prefix('₽')
                        ->helperText('Обязательно при обязательной сборке; иначе необязательно. Пусто — сборка недоступна, 0 — бесплатна. Фиксированная сумма за заказ.')
                        ->required(fn ($get) => (bool) $get('service_tariffs.requires_assembly')),
                    TextInput::make('service_tariffs.assembly_days')->label('Срок сборки')->integer()->minValue(0)->suffix('дн.')
                        ->helperText('Необязательно. Отдельный срок сборки в днях; не прибавляется автоматически к сроку перевозки. Пусто — срок не указан.'),
                    \Filament\Forms\Components\Repeater::make('service_tariffs.handling')->label('Тарифы подъёма')->defaultItems(0)
                        ->helperText('Необязательно. Без записей подъём недоступен. Каждый тип добавляйте один раз.')->schema([
                            Select::make('id')->label('Тип обработки')->options(fn () => \App\Models\Shipping\DeliveryHandlingType::where('is_active', true)->pluck('name', 'id'))
                                ->required()->searchable()->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                ->helperText('Обязательно для записи. Определяет способ подъёма и ограничения по этажу.'),
                            TextInput::make('base_price')->label('Базовая стоимость')->numeric()->minValue(0)->prefix('₽')
                                ->helperText('Необязательно, если заданы специальные цены. Полная цена подъёма за заказ при отсутствии тарифа для выбранного этажа; не цена за этаж.'),
                            TextInput::make('elevator_price')->label('Фиксированная стоимость для типа «Лифт»')->numeric()->minValue(0)->prefix('₽')
                                ->helperText('Необязательно. Применяется только к типу с кодом elevator и имеет приоритет над базовой ценой и таблицей этажей.'),
                            \Filament\Forms\Components\Repeater::make('floor_prices')->label('Полная стоимость для конкретного этажа')->defaultItems(0)->schema([
                                TextInput::make('floor')->label('Этаж')->integer()->minValue(0)->maxValue(300)->required()
                                    ->helperText('Обязательно для строки. Этаж покупателя; один этаж нельзя указать дважды.'),
                                TextInput::make('price')->label('Стоимость')->numeric()->minValue(0)->prefix('₽')->required()
                                    ->helperText('Обязательно для строки. Полная стоимость подъёма на этот этаж, не доплата к базовой цене. 0 — бесплатно.'),
                            ])->columns(2),
                        ])->columnSpanFull(),
                    \Filament\Forms\Components\Repeater::make('service_tariffs.additional')->label('Дополнительные услуги')->defaultItems(0)
                        ->helperText('Необязательно. Покупателю доступны только перечисленные активные услуги с фиксированной ценой.')->schema([
                            Select::make('id')->label('Услуга')->options(fn () => \App\Models\Shipping\AdditionalService::where('is_active', true)->where('price_type', 'fixed')->pluck('name', 'id'))
                                ->required()->searchable()->disableOptionsWhenSelectedInSiblingRepeaterItems()
                                ->helperText('Обязательно для записи. Название из справочника услуг; не добавляйте одну услугу дважды.'),
                            TextInput::make('price')->label('Стоимость в этом профиле')->numeric()->minValue(0)->prefix('₽')->required()
                                ->helperText('Обязательно для записи. Фиксированная цена услуги за заказ именно для этого профиля. 0 — бесплатно.'),
                        ])->columns(2)->columnSpanFull(),
                ])->columnSpanFull();
    }
}
