<?php

namespace Tests\Unit;

use App\Services\Shipping\DeliveryZoneMap;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeliveryZoneMapTest extends TestCase
{
    private const SQUARE = [[39.5, 52.5], [39.7, 52.5], [39.7, 52.7], [39.5, 52.7], [39.5, 52.5]];

    public function test_geojson_zones_keep_names_and_contain_points(): void
    {
        $zones = (new DeliveryZoneMap)->parse(json_encode(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['description' => 'Липецк'], 'geometry' => ['type' => 'Polygon', 'coordinates' => [self::SQUARE]]],
            ['type' => 'Feature', 'properties' => ['description' => 'Липецк'], 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[self::SQUARE]]]],
            ['type' => 'Feature', 'properties' => [], 'geometry' => ['type' => 'Point', 'coordinates' => [39.6, 52.6]]],
        ]]));

        $this->assertSame(['Липецк', 'Липецк (2)'], array_column($zones, 'name'));
        $this->assertTrue((new DeliveryZoneMap)->contains($zones, 52.6, 39.6));
        $this->assertFalse((new DeliveryZoneMap)->contains($zones, 52.8, 39.6));
    }

    public function test_kml_polygon_with_hole(): void
    {
        $kml = '<?xml version="1.0"?><kml xmlns="http://www.opengis.net/kml/2.2"><Document><Placemark><name>Область</name><Polygon>'
            .'<outerBoundaryIs><LinearRing><coordinates>39.5,52.5,0 39.7,52.5,0 39.7,52.7,0 39.5,52.7,0 39.5,52.5,0</coordinates></LinearRing></outerBoundaryIs>'
            .'<innerBoundaryIs><LinearRing><coordinates>39.58,52.58 39.62,52.58 39.62,52.62 39.58,52.62 39.58,52.58</coordinates></LinearRing></innerBoundaryIs>'
            .'</Polygon></Placemark></Document></kml>';
        $zones = (new DeliveryZoneMap)->parse($kml);

        $this->assertSame('Область', $zones[0]['name']);
        $this->assertFalse((new DeliveryZoneMap)->contains($zones, 52.6, 39.6));
        $this->assertTrue((new DeliveryZoneMap)->contains($zones, 52.52, 39.52));
    }

    public function test_file_without_polygons_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new DeliveryZoneMap)->parse('{"type":"Point","coordinates":[39.6,52.6]}');
    }
}
