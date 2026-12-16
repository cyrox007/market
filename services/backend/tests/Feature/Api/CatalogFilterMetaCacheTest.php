<?php

namespace Tests\Feature\Api;

use App\Services\Product\CatalogFilterMetaCache;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CatalogFilterMetaCacheTest extends TestCase
{
    public function test_stale_filter_payload_is_returned_immediately_while_another_request_refreshes_it(): void
    {
        config(['cache.catalog_fill.wait_seconds' => 0]);
        $key = 'catalog-filter-meta:stale-while-refresh';
        $stale = ['price' => ['min' => 100, 'max' => 500]];
        Cache::put($key.':stale', $stale, 1800);

        $lock = Cache::store()->getStore()->lock('catalog-fill:'.hash('sha256', $key), 120);
        $this->assertTrue($lock->get());

        try {
            $called = false;
            $actual = app(CatalogFilterMetaCache::class)->remember($key, function () use (&$called): array {
                $called = true;

                return ['price' => ['min' => 200, 'max' => 600]];
            });

            $this->assertSame($stale, $actual);
            $this->assertFalse($called);
        } finally {
            $lock->release();
        }
    }

    public function test_successful_refresh_updates_fresh_and_stale_payloads(): void
    {
        $key = 'catalog-filter-meta:fresh-refresh';
        $fresh = ['price' => ['min' => 200, 'max' => 600]];

        $actual = app(CatalogFilterMetaCache::class)->remember($key, fn () => $fresh);

        $this->assertSame($fresh, $actual);
        $this->assertSame($fresh, Cache::get($key));
        $this->assertSame($fresh, Cache::get($key.':stale'));
    }
}
