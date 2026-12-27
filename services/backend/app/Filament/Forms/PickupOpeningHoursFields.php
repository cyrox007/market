<?php

namespace App\Filament\Forms;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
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
            ->defaultItems(0)->maxItems(HolidayClosureRange::MAX_DATES)
            ->itemLabel(function (array $state): string {
                $date = $state['date'] ?? '';
                if (! $date) return 'Новая дата';
                $label = preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
                    ? $parts[3].'.'.$parts[2].'.'.$parts[1] : $date;
                return $label.' — '.(! empty($state['is_closed']) ? 'Закрыто' : 'Особые часы');
            })
            ->addActionLabel('Добавить особый день')
            ->hintAction(Action::make('closePeriod')->label('Закрыть на период')->button()
                ->visible(fn (Repeater $component): bool => ! $component->isDisabled() && ! $component->isHidden())
                ->modalHeading('Закрыть на период')
                ->modalDescription('Даты включительно. Уже заданные даты и особые часы НЕ заменяются; изменить их можно отдельно. Список будет добавлен в форму, сохраните её как обычно.')
                ->modalSubmitActionLabel('Добавить закрытые дни')
                ->schema([
                    DatePicker::make('from')->label('С даты')->format('Y-m-d')->displayFormat('d.m.Y')->required(),
                    DatePicker::make('until')->label('По дату (включительно)')->format('Y-m-d')->displayFormat('d.m.Y')->required(),
                ])->action(function (Repeater $component, array $data, Action $action): void {
                    if ($component->isDisabled() || $component->isHidden()) {
                        $action->halt();
                        return;
                    }
                    $items = $component->getRawState() ?? [];
                    try {
                        $result = HolidayClosureRange::additions($items, $data['from'], $data['until']);
                    } catch (\InvalidArgumentException $exception) {
                        Notification::make()->danger()->title('Период не добавлен')->body($exception->getMessage())->send();
                        $action->halt();
                        return;
                    }
                    foreach ($result['rows'] as $row) {
                        $key = $component->generateUuid();
                        if ($key !== null) {
                            $items[$key] = $row;
                        } else {
                            $items[] = $row;
                        }
                    }
                    $component->rawState($items);
                    $component->callAfterStateUpdated();
                    $component->shouldPartiallyRenderAfterActionsCalled() ? $component->partiallyRender() : null;
                    $notice = Notification::make()->title('Добавлено закрытых дней: '.count($result['rows']))
                        ->body('Уже заданные даты сохранены: '.$result['skipped'].'. Сохраните форму, чтобы применить изменения.');
                    ($result['skipped'] ? $notice->warning() : $notice->success())->send();
                }))
            ->schema([
                DatePicker::make('date')->label('Дата')->format('Y-m-d')->displayFormat('d.m.Y')->required(),
                Toggle::make('is_closed')->label('Закрыто')->default(false),
                self::intervals(),
            ])->columns(2)->helperText('Конкретная дата заменяет обычный график. Для закрытого дня не добавляйте интервалы.');
    }

    private static function intervals(): Repeater
    {
        return Repeater::make('intervals')->label('Часы работы, включая перерывы')->addActionLabel('Добавить интервал')->defaultItems(0)->maxItems(5)->schema([
            TextInput::make('opens')->label('Открытие')->placeholder('09:00')->required()->rules(['date_format:H:i']),
            TextInput::make('closes')->label('Закрытие')->placeholder('18:00')->required()->rules(['date_format:H:i']),
        ])->columns(2)->columnSpanFull();
    }
}
