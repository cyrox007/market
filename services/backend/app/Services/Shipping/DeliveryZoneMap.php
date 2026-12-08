<?php

namespace App\Services\Shipping;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;

/** Зоны доставки из файла карты: разбор GeoJSON/KML и попадание точки в зону. */
class DeliveryZoneMap
{
    /** @return list<array{name: string, polygons: list<list<list<array{0: float, 1: float}>>>}> */
    public function parse(string $contents): array
    {
        $contents = ltrim($contents, "\xEF\xBB\xBF \t\n\r");
        $zones = str_starts_with($contents, '<') ? $this->fromKml($contents) : $this->fromGeoJson($contents);
        if ($zones === []) {
            throw ValidationException::withMessages(['map_file' => 'В файле нет ни одной зоны (многоугольника).']);
        }

        return $this->verify($this->uniqueNames($zones));
    }

    public function verify(array $zones): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['map_zones' => $message]);
        if ($zones === []) {
            $fail('Загрузите файл карты и выберите хотя бы одну зону.');
        }
        foreach ($zones as $zone) {
            $name = (string) ($zone['name'] ?? '');
            if (! is_array($zone['polygons'] ?? null) || $zone['polygons'] === []) {
                $fail("Зона «{$name}» не содержит контура.");
            }
            foreach ($zone['polygons'] as $rings) {
                foreach ((array) $rings as $ring) {
                    if (! is_array($ring) || count($ring) < 4) {
                        $fail("Контур зоны «{$name}» должен содержать не меньше трёх точек.");
                    }
                    foreach ($ring as $point) {
                        if (! is_array($point) || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
                            || abs((float) $point[0]) > 180 || abs((float) $point[1]) > 90) {
                            $fail("В зоне «{$name}» есть координаты вне допустимых пределов.");
                        }
                    }
                    if ((float) $ring[0][0] !== (float) end($ring)[0] || (float) $ring[0][1] !== (float) end($ring)[1]) {
                        $fail("Контур зоны «{$name}» не замкнут.");
                    }
                }
            }
        }

        return array_values($zones);
    }

    /** Точка внутри зоны по правилу чёт-нечет: внутренние контуры многоугольника вырезают область. */
    public function contains(array $zones, float $latitude, float $longitude): bool
    {
        foreach ($zones as $zone) {
            foreach ($zone['polygons'] ?? [] as $rings) {
                $inside = false;
                foreach ($rings as $ring) {
                    $count = count($ring);
                    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
                        [$xi, $yi] = [(float) $ring[$i][0], (float) $ring[$i][1]];
                        [$xj, $yj] = [(float) $ring[$j][0], (float) $ring[$j][1]];
                        if (($yi > $latitude) !== ($yj > $latitude)
                            && $longitude < ($xj - $xi) * ($latitude - $yi) / ($yj - $yi) + $xi) {
                            $inside = ! $inside;
                        }
                    }
                }
                if ($inside) {
                    return true;
                }
            }
        }

        return false;
    }

    private function fromGeoJson(string $contents): array
    {
        $data = json_decode($contents, true);
        if (! is_array($data)) {
            throw ValidationException::withMessages(['map_file' => 'Файл не распознан: нужен GeoJSON или KML.']);
        }
        $features = match ($data['type'] ?? null) {
            'FeatureCollection' => $data['features'] ?? [],
            'Feature' => [$data],
            default => [['geometry' => $data, 'properties' => []]],
        };
        $zones = [];
        foreach ($features as $feature) {
            $polygons = $this->geoJsonPolygons($feature['geometry'] ?? null);
            if ($polygons !== []) {
                $properties = $feature['properties'] ?? [];
                $zones[] = ['name' => $this->name($properties['name'] ?? $properties['description'] ?? $properties['iconCaption'] ?? null, count($zones)),
                    'polygons' => $polygons];
            }
        }

        return $zones;
    }

    private function geoJsonPolygons(?array $geometry): array
    {
        return match ($geometry['type'] ?? null) {
            'Polygon' => [$this->rings($geometry['coordinates'] ?? [])],
            'MultiPolygon' => array_map(fn ($polygon) => $this->rings($polygon), $geometry['coordinates'] ?? []),
            'GeometryCollection' => array_merge([], ...array_map(fn ($part) => $this->geoJsonPolygons($part), $geometry['geometries'] ?? [])),
            default => [],
        };
    }

    private function rings(array $rings): array
    {
        return array_map(fn ($ring) => array_map(fn ($point) => [(float) ($point[0] ?? 0), (float) ($point[1] ?? 0)], (array) $ring), $rings);
    }

    private function fromKml(string $contents): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw ValidationException::withMessages(['map_file' => 'Файл не распознан: нужен GeoJSON или KML.']);
        }
        $zones = [];
        foreach ($xml->xpath('//*[local-name()="Placemark"]') as $placemark) {
            $polygons = [];
            foreach ($placemark->xpath('.//*[local-name()="Polygon"]') as $polygon) {
                $rings = [];
                foreach ($polygon->xpath('./*[local-name()="outerBoundaryIs" or local-name()="innerBoundaryIs"]//*[local-name()="coordinates"]') as $coordinates) {
                    $rings[] = $this->kmlRing((string) $coordinates);
                }
                if ($rings !== []) {
                    $polygons[] = $rings;
                }
            }
            if ($polygons !== []) {
                $name = $placemark->xpath('./*[local-name()="name"]')[0] ?? $placemark->xpath('./*[local-name()="description"]')[0] ?? null;
                $zones[] = ['name' => $this->name($name === null ? null : (string) $name, count($zones)), 'polygons' => $polygons];
            }
        }

        return $zones;
    }

    private function kmlRing(string $coordinates): array
    {
        $points = preg_split('/\s+/', trim($coordinates), -1, PREG_SPLIT_NO_EMPTY);

        return array_map(function (string $point): array {
            $parts = explode(',', $point);

            return [(float) ($parts[0] ?? 0), (float) ($parts[1] ?? 0)];
        }, $points);
    }

    private function name(?string $name, int $index): string
    {
        $name = trim(strip_tags((string) $name));

        return $name === '' ? 'Зона '.($index + 1) : mb_substr($name, 0, 120);
    }

    private function uniqueNames(array $zones): array
    {
        $seen = [];
        foreach ($zones as &$zone) {
            $base = $zone['name'];
            $seen[$base] = ($seen[$base] ?? 0) + 1;
            if ($seen[$base] > 1) {
                $zone['name'] = "{$base} ({$seen[$base]})";
            }
        }

        return $zones;
    }
}
