<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Services\Account\RegistrationDrafts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class RegistrationDraftsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Replace only the named Redis store with an in-memory implementation.
        // The default remains database to detect accidental use of the default.
        config([
            'cache.default' => 'database',
            'cache.stores.redis' => ['driver' => 'array', 'serialize' => false],
            'registration.pending_ttl_seconds' => 600,
            'registration.max_lifetime_seconds' => 3600,
        ]);
        app('cache')->forgetDriver('redis');
    }

    public function test_pending_draft_is_encrypted_and_does_not_create_database_records(): void
    {
        $service = app(RegistrationDrafts::class);
        $users = User::count();
        $requests = DB::table('account_email_requests')->count();
        $cacheRows = DB::table('cache')->count();

        $result = $service->create('  Buyer@Example.COM  ', 'password123', 'privacy-v1', 'terms-v1');
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $result['registration_id']);
        $this->assertSame(600, $result['expires_in']);
        $this->assertSame(['registration_id', 'expires_in'], array_keys($result));

        $key = 'registration:draft:'.hash('sha256', $result['registration_id']);
        $raw = Cache::store('redis')->get($key);
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('buyer@example.com', $raw);
        $this->assertStringNotContainsString('password123', $raw);

        $draft = $service->read($result['registration_id']);
        $this->assertSame('pending', $draft['state']);
        $this->assertSame('buyer@example.com', $draft['email']);
        $this->assertTrue(Hash::check('password123', $draft['password_hash']));
        $this->assertArrayNotHasKey('password', $draft);
        $this->assertSame('privacy-v1', $draft['consents']['privacy_version']);
        $this->assertSame('terms-v1', $draft['consents']['terms_version']);
        $this->assertSame($draft['created_at'], $draft['consents']['accepted_at']);
        $this->assertNull($draft['verified_at']);
        $this->assertSame(600, $draft['expires_at'] - $draft['created_at']);
        $this->assertSame(3600, $draft['deadline_at'] - $draft['created_at']);
        $this->assertSame($users, User::count());
        $this->assertSame($requests, DB::table('account_email_requests')->count());
        $this->assertSame($cacheRows, DB::table('cache')->count());
    }

    public function test_drafts_expire_and_reads_do_not_extend_their_lifetime(): void
    {
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];

        $this->travel(9)->minutes();
        $this->assertNotNull($service->read($id));
        $this->travel(1)->minutes();
        $this->assertNull($service->read($id));
        $this->assertNull(Cache::store('redis')->get('registration:draft:'.hash('sha256', $id)));
        $this->travelBack();
    }

    public function test_attempt_ids_are_independent_and_cancellation_is_scoped(): void
    {
        $service = app(RegistrationDrafts::class);
        $first = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $second = $service->create('buyer@example.com', 'password456', 'p1', 't1')['registration_id'];

        $this->assertNotSame($first, $second);
        $this->assertNull($service->read('invalid'));
        $this->assertFalse($service->forget('invalid'));
        $this->assertTrue($service->forget($first));
        $this->assertNull($service->read($first));
        $this->assertTrue(Hash::check('password456', $service->read($second)['password_hash']));
    }

    public function test_redis_failure_does_not_fall_back_to_default_database_store(): void
    {
        $users = User::count();
        $rows = DB::table('cache')->count();
        Cache::shouldReceive('store')->once()->with('redis')->andThrow(new RuntimeException('Redis unavailable'));

        try {
            app(RegistrationDrafts::class)->create('buyer@example.com', 'password123', 'p1', 't1');
            $this->fail('A failed Redis write must not create a registration.');
        } catch (RuntimeException $error) {
            $this->assertSame('Redis unavailable', $error->getMessage());
        }

        $this->assertSame($users, User::count());
        $this->assertSame($rows, DB::table('cache')->count());
    }
}
