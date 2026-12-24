<?php

namespace App\Services\Fiscalization;

use App\Models\Payment\FiscalSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ConnectionSettings
{
    public const TAX_SYSTEMS = ['Common', 'Simple', 'SimpleInOut', 'UnifiedAgricultural', 'Patent'];

    public const VAT = ['VatNo', 'Vat0', 'Vat5', 'Vat7', 'Vat10', 'Vat22'];

    public const PUBLIC_FIELDS = [
        'inn', 'device_id', 'taxation', 'goods_vat', 'services_vat', 'settlement_address', 'mode', 'cutover_at',
    ];

    public function all(): array
    {
        return array_replace(config('fiscalization'), FiscalSettings::find(1)?->settings ?? []);
    }

    public function save(array $input, int $actor): void
    {
        $values = Validator::make($input, [
            'inn' => ['required', 'regex:/^\d{10}(?:\d{2})?$/D'],
            'device_id' => ['nullable', 'integer', 'min:1'],
            'taxation' => ['nullable', 'required_if:mode,ferma', Rule::in(self::TAX_SYSTEMS)],
            'goods_vat' => ['nullable', 'required_if:mode,ferma', Rule::in(self::VAT)],
            'services_vat' => ['nullable', 'required_if:mode,ferma', Rule::in(self::VAT)],
            'settlement_address' => ['nullable', 'required_if:mode,ferma', 'string', 'max:255'],
            'mode' => ['required', Rule::in(['off', 'sberbank', 'ferma'])],
            'cutover_at' => ['nullable', 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s\Z', 'required_unless:mode,off'],
            'login' => ['nullable', 'string', 'max:255', 'required_with:password'],
            'password' => ['nullable', 'string', 'max:255', 'required_with:login'],
        ])->validate();

        FiscalSettings::query()->firstOrCreate(['id' => 1], ['settings' => []]);
        DB::transaction(function () use ($values, $actor): void {
            $row = FiscalSettings::query()->lockForUpdate()->findOrFail(1);
            $settings = array_replace($row->settings, array_filter($values, fn ($value) => filled($value)));
            foreach (['device_id', 'cutover_at'] as $field) {
                $settings[$field] = $values[$field] ?? null;
            }
            $row->fill(['settings' => $settings, 'updated_by' => $actor])->save();
        }, 3);
    }
}
