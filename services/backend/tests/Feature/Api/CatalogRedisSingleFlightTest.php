<?php

namespace Tests\Feature\Api;

use App\Models\Product\Product;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Real shared Redis; never run against an unspecified or production host. */
class CatalogRedisSingleFlightTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('RUN_CATALOG_REDIS_TESTS') !== '1') {
            $this->markTestSkipped('Requires an isolated Redis test instance.');
        }

        // Guard against accidentally using a remote Redis from .env.
        foreach (['default', 'cache'] as $connection) {
            $this->assertContains(config("database.redis.{$connection}.host"), ['127.0.0.1', 'localhost', '::1']);
            $this->assertEmpty(config("database.redis.{$connection}.url"));
        }

        config(['cache.default' => 'redis']);
    }

    private function worker(string $key, string $tag, int $wait = 0): array
    {
        $script = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$repo = \Illuminate\Support\Facades\Cache::store('redis')->tags([$argv[2]]);
try {
    $result = \App\Models\Product\Product::rememberSingleFlight($repo, $argv[1], 60, fn () => 'child', (int) $argv[3]);
    echo json_encode(['value' => $result]);
} catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
    echo json_encode(['busy' => true]);
}
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, $key, $tag, (string) $wait], base_path(), [
            'APP_ENV' => 'testing',
            'CACHE_STORE' => 'redis',
            'CACHE_PREFIX' => (string) config('cache.prefix'),
            'REDIS_PREFIX' => (string) config('database.redis.options.prefix'),
            'REDIS_CLIENT' => (string) config('database.redis.client'),
            'REDIS_HOST' => (string) config('database.redis.cache.host'),
            'REDIS_PORT' => (string) config('database.redis.cache.port'),
            'REDIS_CACHE_DB' => (string) config('database.redis.cache.database'),
            'REDIS_DB' => (string) config('database.redis.default.database'),
            'REDIS_CACHE_CONNECTION' => (string) config('cache.stores.redis.connection'),
            'REDIS_CACHE_LOCK_CONNECTION' => (string) config('cache.stores.redis.lock_connection'),
        ]);
        $process->setTimeout(15);
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_independent_worker_cannot_fill_a_locked_key_but_can_read_a_hit(): void
    {
        $key = 'catalog-ci:'.Str::uuid();
        $tag = $key.':tag';
        $repo = Cache::store('redis')->tags([$tag]);
        $lock = $repo->getStore()->lock('catalog-fill:'.hash('sha256', $key), 60);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(['busy' => true], $this->worker($key, $tag, 1));
            $this->assertNull($repo->get($key));
            $repo->put($key, 'parent', 60);
            $this->assertSame(['value' => 'parent'], $this->worker($key, $tag));
            $this->assertSame('parent', $repo->get($key));
        } finally {
            $lock->release();
            $repo->forget($key);
        }

        try {
            $this->assertSame(['value' => 'child'], $this->worker($key, $tag));
            $this->assertSame('child', $repo->get($key));
        } finally {
            $repo->flush();
        }
    }

    public function test_expired_producer_does_not_replace_the_new_owner_result(): void
    {
        $key = 'catalog-ci:'.Str::uuid();
        $tag = $key.':tag';
        $repo = Cache::store('redis')->tags([$tag]);
        config(['cache.catalog_fill.lease_seconds' => 1]);
        try {
            $result = Product::rememberSingleFlight($repo, $key, 60, function () use ($key, $tag) {
                usleep(1_200_000);
                $this->assertSame(['value' => 'child'], $this->worker($key, $tag));

                return 'expired-parent';
            }, 0);
            $this->assertSame('child', $result);
            $this->assertSame('child', $repo->get($key));
        } finally {
            $repo->flush();
        }
    }

    public function test_exception_releases_redis_lock_and_revision_change_is_independent(): void
    {
        $key = 'catalog-ci:'.Str::uuid();
        $tag = $key.':tag';
        $repo = Cache::store('redis')->tags([$tag]);
        try {
            try {
                Product::rememberSingleFlight($repo, $key, 60, fn () => throw new \RuntimeException('fill failed'), 0);
                $this->fail('Expected producer failure.');
            } catch (\RuntimeException $error) {
                $this->assertSame('fill failed', $error->getMessage());
            }
            $this->assertSame(['value' => 'child'], $this->worker($key, $tag));
            $repo->flush();
            $this->assertNull($repo->get($key));

            // Catalog revisions are part of the logical key. A previous fill
            // cannot serialize or overwrite the next revision's result.
            $oldLock = $repo->getStore()->lock('catalog-fill:'.hash('sha256', $key), 60);
            $this->assertTrue($oldLock->get());
            try {
                $this->assertSame(['value' => 'child'], $this->worker($key.':next-revision', $tag));
                $this->assertNull($repo->get($key));
            } finally {
                $oldLock->release();
            }
        } finally {
            $repo->flush();
        }
    }
}
