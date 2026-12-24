<?php

namespace App\Services\Product;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Cache filter facets with stale-while-revalidate semantics.
 *
 * The first request after expiry owns the refresh lock. Concurrent requests
 * immediately receive the last good payload instead of waiting for the costly
 * facet query. If no stale value exists yet, they wait for the bounded fill.
 */
class CatalogFilterMetaCache
{
    public function remember(string $key, callable $callback, int $ttl = 300, int $staleTtl = 1800): array
    {
        $repository = Cache::store();
        $cached = $repository->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $store = $repository->getStore();
        if (! $store instanceof LockProvider) {
            $value = $repository->remember($key, $ttl, $callback);
            if (is_array($value)) {
                $repository->put($key.':stale', $value, $staleTtl);
            }

            return $value;
        }

        $leaseSeconds = max(1, min(600, (int) config('cache.catalog_fill.lease_seconds', 120)));
        $waitSeconds = max(0, min(10, (int) config('cache.catalog_fill.wait_seconds', 2)));
        $pollMs = max(50, min(500, (int) config('cache.catalog_fill.poll_ms', 100)));
        $lock = $store->lock('catalog-fill:'.hash('sha256', $key), $leaseSeconds)
            ->betweenBlockedAttemptsSleepFor($pollMs);

        if (! $lock->get()) {
            $stale = $repository->get($key.':stale');
            if (is_array($stale)) {
                return $stale;
            }

            try {
                $lock->block($waitSeconds);
            } catch (LockTimeoutException $error) {
                $fresh = $repository->get($key);
                if (is_array($fresh)) {
                    return $fresh;
                }

                $stale = $repository->get($key.':stale');
                if (is_array($stale)) {
                    return $stale;
                }

                throw $error;
            }
        }

        try {
            $cached = $repository->get($key);
            if (is_array($cached)) {
                return $cached;
            }

            $value = $callback();
            if (! is_array($value)) {
                throw new \UnexpectedValueException('Catalog filter metadata callback must return an array.');
            }

            if (! $lock->isOwnedByCurrentProcess()) {
                $fresh = $repository->get($key);
                if (is_array($fresh)) {
                    return $fresh;
                }

                $stale = $repository->get($key.':stale');
                if (is_array($stale)) {
                    return $stale;
                }

                throw new LockTimeoutException('Catalog filter metadata refresh lease expired.');
            }

            $repository->put($key, $value, $ttl);
            $repository->put($key.':stale', $value, $staleTtl);

            return $value;
        } finally {
            $lock->release();
        }
    }
}
