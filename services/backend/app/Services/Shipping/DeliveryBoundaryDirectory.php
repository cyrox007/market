<?php

namespace App\Services\Shipping;

use App\Models\Shipping\DeliveryTerritoryBoundary;
use App\Services\Address\AddressDirectoryClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Импорт только сопоставленных по идентификаторам геометрий; никаких догадок по названиям. */
class DeliveryBoundaryDirectory
{
    public const MAX_FEATURES = 200;
    public const MAX_POINTS = 60000;

    public function import(string $regionId, array $collection, string $source, string $date, bool $preview = true): array
    {
        $this->validateMetadata($regionId, $source, $date);
        $directory = app(AddressDirectoryClient::class);
        $region = $directory->hierarchy($regionId);
        if (($region['target']['kind'] ?? null) !== 'region' || ($region['target']['externalId'] ?? null) !== $regionId) {
            $this->invalid('Выбранный идентификатор не является регионом справочника.');
        }
        $features = $collection['features'] ?? null;
        if (($collection['type'] ?? null) !== 'FeatureCollection' || ! is_array($features)
            || ! array_is_list($features) || count($features) < 1 || count($features) > self::MAX_FEATURES) {
            $this->invalid('Требуется FeatureCollection от 1 до 200 объектов одного региона.');
        }
        $rows = [];
        $points = 0;
        foreach ($features as $feature) {
            if (! is_array($feature) || ($feature['type'] ?? null) !== 'Feature') {
                $this->invalid('Некорректный объект GeoJSON.');
            }
            $id = $feature['properties']['externalId'] ?? null;
            if (! is_string($id) || $id === '' || strlen($id) > 128 || isset($rows[$id])) {
                $this->invalid('Каждой территории нужен уникальный properties.externalId справочника.');
            }
            $geometry = $this->geometry($feature['geometry'] ?? null, $points);
            $snapshot = $directory->hierarchy($id);
            $target = \App\Services\Address\AddressHierarchy::territoryTarget($snapshot);
            if (($target['externalId'] ?? null) !== $id
                || ! in_array($target['kind'] ?? null, ['area', 'municipality', 'settlement'], true)
                || ! collect($snapshot['path'] ?? [])->contains(fn ($node) => ($node['kind'] ?? null) === 'region' && ($node['externalId'] ?? null) === $regionId)) {
                $this->invalid('Территория '.$id.' не подтверждена в выбранном регионе.');
            }
            $destination = app(WarehouseCoverage::class)->destination(null, $snapshot);
            $rows[$id] = [
                'external_id' => $id,
                'region_external_id' => $regionId,
                'label' => mb_substr((string) ($snapshot['label'] ?? $target['label'] ?? $target['name'] ?? $id), 0, 255),
                'kind' => $target['kind'],
                'hierarchy' => ['path' => $destination['path'], 'municipalPath' => $destination['municipalPath'], 'external_id' => $id],
                'geometry' => $geometry,
                'source' => $source,
                'source_date' => $date,
            ];
        }
        if (! $preview) {
            // Полный снимок одного региона; существующие правила доставки не меняются.
            DB::transaction(function () use ($regionId, $rows): void {
                DeliveryTerritoryBoundary::where('region_external_id', $regionId)->delete();
                foreach ($rows as $row) {
                    DeliveryTerritoryBoundary::create($row);
                }
            });
        }

        return ['region' => $region['label'] ?? $regionId, 'territories' => count($rows), 'points' => $points, 'preview' => $preview];
    }

    public function options(?string $regionId, string $search = ''): array
    {
        if (blank($regionId)) {
            return [];
        }

        return DeliveryTerritoryBoundary::where('region_external_id', $regionId)
            ->when(trim($search) !== '', fn ($query) => $query->where('label', 'like', '%'.str_replace(['%', '_'], ['', ''], trim($search)).'%'))
            ->orderBy('label')->limit(50)->pluck('label', 'external_id')->all();
    }

    public function search(?string $regionId, string $search): array
    {
        $options = $this->options($regionId, $search);
        $id = trim($search);
        if (! $regionId || isset($options[$id]) || ! preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $id)) {
            return $options;
        }
        try {
            $snapshot = app(AddressDirectoryClient::class)->hierarchy($id);
            $target = \App\Services\Address\AddressHierarchy::territoryTarget($snapshot);
            if (($target['externalId'] ?? null) === $id
                && in_array($target['kind'] ?? null, ['area', 'municipality', 'settlement'], true)
                && collect($snapshot['path'] ?? [])->contains(fn ($node) => ($node['kind'] ?? null) === 'region' && ($node['externalId'] ?? null) === $regionId)) {
                $options[$id] = $snapshot['label'] ?? $target['label'] ?? $id;
            }
        } catch (\RuntimeException|ValidationException $error) {
            // Отсутствие результата не является подтверждением принадлежности.
            report($error);
        }

        return $options;
    }

    private function validateMetadata(string $regionId, string $source, string $date): void
    {
        \Illuminate\Support\Facades\Validator::make(['region' => $regionId, 'source' => $source, 'date' => $date], [
            'region' => 'required|string|max:128', 'source' => 'required|string|max:255', 'date' => 'required|date_format:Y-m-d|before_or_equal:today',
        ])->validate();
    }

    private function geometry(mixed $geometry, int &$points): array
    {
        $type = is_array($geometry) ? ($geometry['type'] ?? null) : null;
        $coordinates = $geometry['coordinates'] ?? null;
        if (! in_array($type, ['Polygon', 'MultiPolygon'], true) || ! is_array($coordinates) || ! array_is_list($coordinates) || $coordinates === []) {
            $this->invalid('Допускаются только непустые Polygon и MultiPolygon в WGS84.');
        }
        $polygons = $type === 'Polygon' ? [$coordinates] : $coordinates;
        foreach ($polygons as $polygon) {
            if (! is_array($polygon) || ! array_is_list($polygon) || $polygon === []) {
                $this->invalid('Некорректный полигон.');
            }
            foreach ($polygon as $ring) {
                if (! is_array($ring) || ! array_is_list($ring) || count($ring) < 4 || reset($ring) !== end($ring)) {
                    $this->invalid('Контур должен быть замкнут и содержать не менее четырёх точек.');
                }
                foreach ($ring as $point) {
                    if (! is_array($point) || ! array_is_list($point) || count($point) !== 2
                        || (! is_int($point[0]) && ! is_float($point[0])) || (! is_int($point[1]) && ! is_float($point[1]))
                        || ! is_finite((float) $point[0]) || ! is_finite((float) $point[1])
                        || abs((float) $point[0]) > 180 || abs((float) $point[1]) > 90 || ++$points > self::MAX_POINTS) {
                        $this->invalid('Некорректные координаты WGS84 или превышен лимит точек. Упростите геометрию.');
                    }
                }
            }
        }

        return ['type' => $type, 'coordinates' => $coordinates];
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['geometry' => $message]);
    }
}
