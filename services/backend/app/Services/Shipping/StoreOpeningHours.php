<?php

namespace App\Services\Shipping;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StoreOpeningHours
{
    public const DEFAULT_TIMEZONE = 'Europe/Moscow';

    public function validate(?array $hours, string $timezone, ?array $exceptions = null): void
    {
        Validator::make(['opening_hours' => $hours, 'timezone' => $timezone, 'opening_exceptions' => $exceptions], [
            'timezone' => 'required|timezone', 'opening_hours' => 'nullable|array|max:7',
            'opening_hours.*.day' => 'required|integer|between:1,7|distinct',
            'opening_hours.*.is_closed' => 'required|boolean', 'opening_hours.*.intervals' => 'present|array|max:5',
            'opening_hours.*.intervals.*.opens' => 'required|date_format:H:i',
            'opening_hours.*.intervals.*.closes' => 'required|date_format:H:i',
            'opening_exceptions' => 'nullable|array|max:366',
            'opening_exceptions.*.date' => 'required|date_format:Y-m-d|distinct',
            'opening_exceptions.*.is_closed' => 'required|boolean',
            'opening_exceptions.*.intervals' => 'present|array|max:5',
            'opening_exceptions.*.intervals.*.opens' => 'required|date_format:H:i',
            'opening_exceptions.*.intervals.*.closes' => 'required|date_format:H:i',
        ])->validate();
        $this->validateIntervals($hours ?? [], 'opening_hours');
        $this->validateIntervals($exceptions ?? [], 'opening_exceptions');
    }

    private function validateIntervals(array $days, string $field): void
    {
        foreach ($days as $day) {
            $previous = null;
            foreach (collect($day['intervals'])->sortBy('opens') as $interval) {
                if ($day['is_closed'] || $interval['opens'] >= $interval['closes'] || ($previous !== null && $interval['opens'] < $previous)) {
                    throw ValidationException::withMessages([$field => 'Проверьте интервалы: закрытый день без интервалов, окончание позже начала, интервалы не пересекаются.']);
                }
                $previous = $interval['closes'];
            }
            if (! $day['is_closed'] && ! $day['intervals']) {
                throw ValidationException::withMessages([$field => 'Для рабочего дня укажите хотя бы один интервал.']);
            }
        }
    }
}
