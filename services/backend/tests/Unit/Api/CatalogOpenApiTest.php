<?php

namespace Tests\Unit\Api;

use PHPUnit\Framework\TestCase;

class CatalogOpenApiTest extends TestCase
{
    public function test_fulfillment_contract_documents_the_canonical_quote_and_checkout_selection(): void
    {
        $spec = json_decode(file_get_contents(__DIR__.'/../../../public/api-docs/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('/api/v1/shipping/quote', $spec['paths']);
        $this->assertArrayNotHasKey('/api/v1/shipping/quotes', $spec['paths']);
        $this->assertArrayHasKey('/api/v1/orders/one-click', $spec['paths']);
        $order = $spec['paths']['/api/v1/orders']['post']['requestBody']['content']['application/json']['schema']['properties'];
        foreach (['directory_external_id', 'warehouse_id', 'store_id'] as $field) {
            $this->assertNotEmpty($order[$field]['description']);
        }
        foreach (['FulfillmentDates', 'WarehouseQuote', 'PickupOption', 'StoreOpeningDay'] as $schema) {
            $this->assertArrayHasKey($schema, $spec['components']['schemas']);
        }
    }

    public function test_product_progressive_loading_documents_optional_lists_and_delivery_context(): void
    {
        $spec = json_decode(file_get_contents(__DIR__.'/../../../public/api-docs/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        $show = $spec['paths']['/api/v1/products/{slug}']['get'];
        $parameters = array_column($show['parameters'], null, 'name');
        $response = $show['responses']['200']['content']['application/json']['schema'];
        foreach (['related', 'bundle'] as $field) {
            $flag = $parameters['include_'.$field];
            $this->assertFalse($flag['required']);
            $this->assertTrue($flag['schema']['default']);
            $this->assertSame('array', $response['properties'][$field]['properties']['data']['type']);
            $this->assertNotContains($field, $response['required'] ?? []);
        }

        $related = $spec['paths']['/api/v1/products/{id}/related']['get'];
        $context = array_column($related['parameters'], 'name');
        foreach (['shipping_location_id', 'region_id', 'directory_external_id', 'latitude', 'longitude'] as $field) {
            $this->assertContains($field, $context);
        }
    }

    public function test_catalog_and_count_document_shared_filters_and_facet_semantics(): void
    {
        $spec = json_decode(file_get_contents(__DIR__.'/../../../public/api-docs/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['/api/v1/products', '/api/v1/products/count'] as $path) {
            $parameters = array_column($spec['paths'][$path]['get']['parameters'], 'name');
            $this->assertSame($parameters, array_values(array_unique($parameters)));
            foreach (['on_sale', 'category_slugs', 'room_slug', 'attr_proizvoditel',
                'width_min', 'width_max', 'depth_min', 'depth_max', 'height_min', 'height_max'] as $name) {
                $this->assertContains($name, $parameters);
            }
        }
        $productParameters = array_column($spec['paths']['/api/v1/products']['get']['parameters'], 'name');
        $this->assertContains('include_filters', $productParameters);
        $this->assertArrayHasKey('/api/v1/products/filters', $spec['paths']);
        $filterParameters = array_column($spec['paths']['/api/v1/products/filters']['get']['parameters'], 'name');
        $this->assertContains('category_slug', $filterParameters);
        $this->assertNotContains('page', $filterParameters);
        $this->assertNotContains('sort_by', $filterParameters);

        $filters = $spec['paths']['/api/v1/products']['get']['responses']['200']['content']['application/json']['schema']['properties']['meta']['properties']['filters'];
        $this->assertSame(['excluding_self'], $filters['properties']['facet_mode']['enum']);
        foreach (['width', 'depth', 'height'] as $key) {
            $this->assertSame(['mm'], $filters['properties']['dimensions']['properties'][$key]['properties']['unit']['enum']);
        }
        $count = $spec['paths']['/api/v1/products/count']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame(['total'], array_keys($count['properties']));
    }
}
