<?php

namespace App\Services\Address;

use App\Models\Inventory\Warehouse;
use Illuminate\Validation\ValidationException;

class WarehouseAddressResolver
{
    public function __construct(private readonly AddressDirectoryClient $directory) {}

    public function resolve(string $id): array
    {
        [$externalId, $number] = array_pad(explode('::', $id, 2), 2, null);
        $number = $number !== null ? rawurldecode($number) : null;
        try {
            $snapshot = $this->directory->hierarchy($externalId);
        } catch (\Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['address_external_id' => 'Адресный API недоступен. Адрес склада не изменён. Повторите позже.']);
        }
        $target = $snapshot['target'] ?? [];
        $isGar = ($target['source'] ?? null) === 'gar';
        if (($target['kind'] ?? null) !== 'building'
            || ! in_array($target['source'] ?? null, ['gar', 'kladr'], true)
            || ($target['externalId'] ?? null) !== $externalId
            || ($isGar && (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $externalId) || $number !== null))
            || empty($snapshot['label'])
            || ! AddressHierarchy::locality($snapshot)) {
            throw ValidationException::withMessages(['address_external_id' => 'Выберите конкретное здание из справочника с полной адресной иерархией.']);
        }
        if (! $isGar) {
            $numbers = array_map('trim', explode(',', $target['name'] ?? ''));
            if ($number === null && count($numbers) === 1) {
                $number = $numbers[0];
            }
            if (! $number || ! in_array($number, $numbers, true) || preg_match('/\d\s*[-–]\s*\d/u', $number)) {
                throw ValidationException::withMessages(['address_external_id' => 'Выберите отдельный номер дома, а не группу или диапазон КЛАДР.']);
            }
            $snapshot['label'] = preg_replace('/'.preg_quote($target['name'], '/').'$/u', $number, $snapshot['label']);
            $snapshot['selectedBuildingNumber'] = $number;
        }
        $snapshot['selectionId'] = $id;

        return [
            'address_external_id' => $externalId,
            'gar_guid' => $isGar ? $externalId : null,
            'kladr_code' => $target['kladrCode'] ?? ($isGar ? null : $externalId),
            'address' => $snapshot['label'],
            'address_snapshot' => $snapshot,
        ];
    }

    private function manualBuilding(array $data, ?Warehouse $record): array
    {
        $error = static fn (string $message) => ValidationException::withMessages(['data.manual_address.number' => $message]);
        $region = $data['directory_region'] ?? null;
        $locality = $data['directory_locality'] ?? null;
        $street = $data['directory_street'] ?? null;
        $region = is_int($region) ? (string) $region : $region;
        $locality = is_int($locality) ? (string) $locality : $locality;
        $street = is_int($street) ? (string) $street : $street;
        $manual = $data['manual_address'] ?? [];
        $number = $manual['number'] ?? null;
        $lat = $manual['latitude'] ?? null;
        $lon = $manual['longitude'] ?? null;

        if (! is_string($region) || blank($region) || ! is_string($locality) || blank($locality)
            || (filled($street) && ! is_string($street))
            || (blank($street) && ! in_array($manual['no_street'] ?? false, [true, 1, '1'], true))
            || ! is_string($number) || ! preg_match('/^\d[\p{L}\p{N} .\/\-]{0,79}$/uD', trim($number))
            || ! is_numeric($lat) || ! is_numeric($lon) || ! is_finite((float) $lat) || ! is_finite((float) $lon)
            || abs((float) $lat) > 90 || abs((float) $lon) > 180) {
            throw $error('Выберите регион, населённый пункт и улицу (или подтвердите отсутствие улицы), укажите номер здания и точные координаты.');
        }
        $number = trim($number);
        $street = $street ?: null;
        $selection = ['region' => $region, 'locality' => $locality, 'street' => $street, 'number' => $number];
        $saved = $record?->address_snapshot ?? [];
        // MySQL JSON objects do not preserve PHP associative insertion order.
        $savedSelection = $saved['manualSelection'] ?? [];
        $sameSelection = is_array($savedSelection) && count($savedSelection) === count($selection)
            && collect($selection)->every(fn ($value, $key): bool =>
                array_key_exists($key, $savedSelection) && $savedSelection[$key] === $value);
        if (($saved['source'] ?? null) === 'manual_building' && $sameSelection
            && abs((float) $record->latitude - (float) $lat) < .00000005
            && abs((float) $record->longitude - (float) $lon) < .00000005) {
            return $record->only(['address_external_id', 'gar_guid', 'kladr_code', 'address', 'address_snapshot', 'latitude', 'longitude', 'coordinate_source', 'coordinate_precision']);
        }
        if (! in_array($manual['confirmed'] ?? false, [true, 1, '1'], true)) {
            throw $error('Подтвердите, что номер здания и точка проверены.');
        }

        try {
            $parent = $this->directory->hierarchy($street ?? $locality);
        } catch (\Throwable $exception) {
            report($exception);
            throw $error('Не удалось проверить адресную иерархию. Адрес склада не изменён.');
        }
        $target = $parent['target'] ?? [];
        $path = array_values($parent['path'] ?? []);
        if (($target['externalId'] ?? null) !== ($street ?? $locality)
            || ! in_array($target['source'] ?? null, ['gar', 'kladr'], true)
            || ($street ? ($target['kind'] ?? null) !== 'street' : ! AddressHierarchy::isLocality($target))
            || blank($parent['label'] ?? null)) {
            throw $error('Выберите действительную улицу или населённый пункт из справочника.');
        }
        if (($path[count($path) - 1]['externalId'] ?? null) !== $target['externalId']) {
            $path[] = $target;
        } else {
            $path[count($path) - 1] = $target;
        }
        if (collect($path)->contains(fn (array $node): bool => ($node['kind'] ?? null) === 'building')
            || ! collect($path)->contains(fn (array $node): bool => ($node['kind'] ?? null) === 'region' && ($node['externalId'] ?? null) === $region)
            || (AddressHierarchy::locality(['path' => $path])['externalId'] ?? null) !== $locality) {
            throw $error('Выбранная улица не соответствует региону или населённому пункту.');
        }

        $path = array_map(static function (array $node): array {
            if (($node['source'] ?? null) === 'kladr' && blank($node['kladrCode'] ?? null)
                && preg_match('/^\d{13,19}$/D', (string) ($node['externalId'] ?? ''))) {
                $node['kladrCode'] = $node['externalId'];
            }

            return $node;
        }, $path);
        $label = $parent['label'].', д. '.$number;
        $snapshot = [
            'source' => 'manual_building', 'manualSelection' => $selection, 'label' => $label, 'path' => $path,
            'target' => ['kind' => 'building', 'source' => 'manual_building', 'name' => $number, 'label' => $label,
                'latitude' => (float) $lat, 'longitude' => (float) $lon, 'coordinateSource' => 'operator', 'coordinatePrecision' => 'warehouse_point'],
        ];

        return [
            'address_external_id' => null, 'gar_guid' => null, 'kladr_code' => null, 'address' => $label,
            'address_snapshot' => $snapshot, 'latitude' => $lat, 'longitude' => $lon,
            'coordinate_source' => 'operator', 'coordinate_precision' => 'warehouse_point',
        ];
    }

    public function prepare(array $data, ?Warehouse $record = null, bool $allowAddressPending = false, bool $allowManualBuilding = false): array
    {
        $siteId = array_key_exists('physical_site_id', $data) ? $data['physical_site_id'] : $record?->physical_site_id;
        $site = $siteId ? \App\Models\Inventory\PhysicalSite::find($siteId) : null;
        if ($siteId && ! $site) {
            throw ValidationException::withMessages(['physical_site_id' => 'Площадка не найдена.']);
        }
        if ($record?->exists && $record->stores()->exists()
            && ((string) $siteId !== (string) $record->physical_site_id
                || ($data['source_type'] ?? $record->source_type) !== 'physical'
                || ($data['stock_mode'] ?? $record->stock_mode) !== 'quantity')) {
            throw ValidationException::withMessages(['physical_site_id' => 'Этот склад хранит остатки магазина. Сначала измените связь в магазине; нельзя незаметно перенести склад или превратить его в виртуальную фабрику.']);
        }
        $manualInput = is_array($data['manual_address'] ?? null) ? $data['manual_address'] : [];
        $manual = filled($manualInput['number'] ?? null)
            || in_array($manualInput['confirmed'] ?? false, [true, 1, '1'], true);
        $wasManual = ($record?->address_snapshot['source'] ?? null) === 'manual_building';
        $pending = in_array($data['address_pending'] ?? false, [true, 1, '1'], true);
        $wasPending = $record?->addressPending() ?? false;
        unset($data['address_pending']);
        if ($allowAddressPending) { unset($data['meta']); }
        $meta = $record?->meta ?? [];
        if ($pending && ! $manual && ! $site && blank($data['address_external_id'] ?? null)) {
            if (! $allowAddressPending || ($record?->exists && ! $wasPending)
                || ($data['source_type'] ?? $record?->source_type ?? 'physical') !== 'physical'
                || ($data['stock_mode'] ?? $record?->stock_mode ?? 'quantity') !== 'quantity'
                || ($data['pickup_enabled'] ?? $record?->pickup_enabled ?? false)
                || ($record?->exists && ($record->deliveryProfiles()->exists() || $record->stores()->exists()))) {
                throw ValidationException::withMessages(['data.address_pending' => 'Режим без адреса разрешён только новому складу с фактическими остатками, без самовывоза и профилей доставки.']);
            }
            unset($data['directory_region'], $data['directory_locality'], $data['directory_street'], $data['manual_address']);
            $meta['address_pending'] = true;

            return array_merge($data, ['address' => null, 'address_external_id' => null, 'gar_guid' => null,
                'kladr_code' => null, 'address_snapshot' => null, 'latitude' => null, 'longitude' => null,
                'coordinate_source' => null, 'coordinate_precision' => null, 'pickup_enabled' => false, 'meta' => $meta]);
        }
        if ($pending && ! $allowAddressPending) {
            throw ValidationException::withMessages(['data.address_pending' => 'Режим без адреса доступен только в форме склада.']);
        }
        if ($wasPending) {
            unset($meta['address_pending']);
            $data['meta'] = $meta;
        }
        if ($manual) {
            if (! $allowManualBuilding || $site || ($data['source_type'] ?? $record?->source_type ?? 'physical') !== 'physical'
                || ($data['stock_mode'] ?? $record?->stock_mode ?? 'quantity') !== 'quantity') {
                throw ValidationException::withMessages(['data.manual_address.number' => 'Ручной адрес доступен только для отдельного физического склада с фактическими остатками.']);
            }
            if (filled($data['address_external_id'] ?? null)) {
                throw ValidationException::withMessages(['data.manual_address.number' => 'Очистите выбранное здание справочника перед ручным вводом.']);
            }
            $resolved = $this->manualBuilding($data, $record);
            if ($wasPending) {
                $data['pickup_enabled'] = false;
            }
            unset($data['directory_region'], $data['directory_locality'], $data['directory_street'],
                $data['manual_address']);

            return array_merge($data, $resolved);
        }
        unset($data['manual_address']);
        $previous = $record?->address_snapshot['selectionId'] ?? $record?->address_external_id;
        $id = array_key_exists('address_external_id', $data) ? $data['address_external_id'] : $previous;
        if ($site) {
            $id = $site->address_snapshot['selectionId'] ?? $site->address_external_id;
        }
        $changed = $wasManual || $id !== $previous || (string) $siteId !== (string) $record?->physical_site_id;
        unset($data['directory_region'], $data['directory_locality'], $data['directory_street']);
        // Derived values must never be accepted from a submitted form.
        unset($data['address'], $data['gar_guid'], $data['kladr_code'], $data['address_snapshot'], $data['coordinate_source'], $data['coordinate_precision']);
        if ($site) {
            $data = array_merge($data, $site->only(['address_external_id', 'gar_guid', 'kladr_code', 'address', 'address_snapshot']));
        } elseif ($id && ($changed || ! $record?->address_snapshot)) {
            $data = array_merge($data, $this->resolve($id));
        } elseif ($id && $record) {
            $data['address_external_id'] = $record->address_external_id;
            $data['address'] = $record->address;
        } elseif ($changed) {
            $data = array_merge($data, ['address' => null, 'gar_guid' => null, 'kladr_code' => null,
                'address_snapshot' => null, 'latitude' => null, 'longitude' => null]);
        }
        if ($changed && $record
            && is_numeric($data['latitude'] ?? null) && is_numeric($data['longitude'] ?? null)
            && (float) $data['latitude'] === (float) $record->latitude
            && (float) $data['longitude'] === (float) $record->longitude) {
            $data['latitude'] = null;
            $data['longitude'] = null;
        }
        $lat = array_key_exists('latitude', $data) ? $data['latitude'] : ($changed ? null : $record?->latitude);
        $lon = array_key_exists('longitude', $data) ? $data['longitude'] : ($changed ? null : $record?->longitude);
        $automatic = $id ? app(BuildingCoordinates::class)->find($data['address_snapshot'] ?? $record?->address_snapshot ?? []) : null;
        if (blank($lat) && blank($lon) && $automatic && ! $site) {
            $lat = $data['latitude'] = $automatic['latitude'];
            $lon = $data['longitude'] = $automatic['longitude'];
        }
        if (($lat !== null && $lat !== '') || ($lon !== null && $lon !== '')) {
            if (! is_numeric($lat) || ! is_numeric($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
                throw ValidationException::withMessages(['latitude' => 'Укажите обе координаты склада в допустимом диапазоне.']);
            }
            $data['coordinate_source'] = 'operator';
            $data['coordinate_precision'] = 'warehouse_point';
            if ($automatic && abs((float) $lat - $automatic['latitude']) < .0000001 && abs((float) $lon - $automatic['longitude']) < .0000001) {
                $data['coordinate_source'] = $automatic['source'];
                $data['coordinate_precision'] = 'building';
            }
        } else {
            $data['latitude'] = null;
            $data['longitude'] = null;
            $data['coordinate_source'] = null;
            $data['coordinate_precision'] = null;
        }
        if (($data['source_type'] ?? $record?->source_type ?? 'physical') === 'physical' && ! $id) {
            throw ValidationException::withMessages(['address_external_id' => 'Выберите здание склада из адресного справочника.']);
        }

        return $data;
    }
}
