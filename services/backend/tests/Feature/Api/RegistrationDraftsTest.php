<?php

namespace Tests\Feature\Api;

use App\Jobs\SendRegistrationCode;
use App\Models\Settings\PublicAuthSettings;
use App\Models\User;
use App\Services\Account\RegistrationDrafts;
use App\Services\Mail\MailEventService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RegistrationDraftsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();

        // Replace only the named Redis store with an in-memory implementation.
        // The default remains database to detect accidental use of the default.
        config([
            'cache.default' => 'database',
            'cache.stores.redis' => ['driver' => 'array', 'serialize' => false],
            'registration.pending_ttl_seconds' => 600,
            'registration.resend_cooldown_seconds' => 60,
            'registration.verified_ttl_seconds' => 1200,
            'registration.max_code_attempts' => 5,
            'queue.default' => 'database',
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

    public function test_code_is_versioned_hmac_and_only_encrypted_redis_job_is_dispatched(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $users = User::count();
        $requests = DB::table('account_email_requests')->count();
        $jobs = DB::table('jobs')->count();

        $result = $service->issueCode($id);
        $this->assertSame(['expires_in' => 600, 'resend_after' => 60], $result);
        $job = $this->queuedCode(0);
        $payload = $this->jobPayload($job);
        $draft = $service->read($id);

        $this->assertSame('redis', $job->connection);
        $this->assertSame('registration-mail', $job->queue);
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeEncrypted::class, $job);
        $this->assertStringNotContainsString($id, serialize($job));
        $this->assertArrayNotHasKey('code', $draft);
        $this->assertMatchesRegularExpression('/\A[0-9]{4}\z/', $payload['code']);
        $this->assertSame($id, $payload['id']);
        $this->assertSame($draft['code_version'], $payload['version']);
        $this->assertSame(hash_hmac('sha256', 'registration-code:v1:'.$id.':'.$payload['code'], config('app.key')), $draft['code_hash']);
        $this->assertSame(0, $draft['code_attempts']);
        $this->assertNull($draft['code_sent_at']);
        $this->assertSame($users, User::count());
        $this->assertSame($requests, DB::table('account_email_requests')->count());
        $this->assertSame($jobs, DB::table('jobs')->count());
    }

    public function test_resend_observes_cooldown_replaces_code_and_preserves_attempt_budget(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $first = $this->jobPayload($this->queuedCode(0));

        // Simulate a future verification transition without implementing REG-04.
        $key = 'registration:draft:'.hash('sha256', $id);
        $draft = $service->read($id);
        $draft['code_attempts'] = 3;
        Cache::store('redis')->put($key, Crypt::encryptString(json_encode($draft, JSON_THROW_ON_ERROR)), 600);

        $this->travel(59)->seconds();
        try {
            $service->issueCode($id);
            $this->fail('Cooldown must reject premature resend.');
        } catch (HttpException $error) {
            $this->assertSame(429, $error->getStatusCode());
            $this->assertSame('1', $error->getHeaders()['Retry-After']);
        }
        Bus::assertDispatchedTimes(SendRegistrationCode::class, 1);
        $this->assertSame($first['version'], $service->read($id)['code_version']);

        $this->travel(1)->seconds();
        $service->issueCode($id);
        $second = $this->jobPayload($this->queuedCode(1));
        $this->assertNotSame($first['code'], $second['code']);
        $this->assertNotSame($first['version'], $second['version']);
        $this->assertSame(3, $service->read($id)['code_attempts']);
        $this->assertSame(2, count($service->read($id)['issued_code_hashes']));
        $this->travelBack();
    }

    public function test_resend_never_extends_beyond_absolute_deadline(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        config(['registration.max_lifetime_seconds' => 660]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $this->travel(599)->seconds();
        $this->assertSame(61, $service->issueCode($id)['expires_in']);
        $this->travel(61)->seconds();
        $this->assertNull($service->read($id));
        $this->expectException(ValidationException::class);
        $service->issueCode($id);
    }

    public function test_worker_skips_stale_expired_cancelled_and_already_sent_challenges(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $first = $this->queuedCode(0);
        $this->travel(60)->seconds();
        $service->issueCode($id);
        $second = $this->queuedCode(1);

        $payload = $this->jobPayload($second);
        $this->mock(MailEventService::class, function ($mock) use ($payload): void {
            $mock->shouldReceive('sendRegistrationCode')->once()
                ->with('buyer@example.com', $payload['code'])->andReturn(true);
        });
        $first->handle($service);
        $second->handle($service);
        $second->handle($service);
        $this->assertNotNull($service->read($id)['code_sent_at']);

        $this->travel(60)->seconds();
        $service->issueCode($id);
        $third = $this->queuedCode(2);
        $service->forget($id);
        $third->handle($service);
        $expired = $service->create('expired@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($expired);
        $fourth = $this->queuedCode(3);
        $this->travel(600)->seconds();
        $fourth->handle($service);
        $this->travelBack();
    }

    public function test_disabled_registration_prevents_queued_mail_and_new_challenges(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        PublicAuthSettings::query()->updateOrCreate(['id' => 1], ['registration_enabled' => false]);
        $this->mock(MailEventService::class, fn ($mock) => $mock->shouldNotReceive('sendRegistrationCode'));
        $this->queuedCode(0)->handle($service);

        try {
            $service->issueCode($id);
            $this->fail('Disabled registration must reject challenge issuance.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        Bus::assertDispatchedTimes(SendRegistrationCode::class, 1);
    }

    public function test_queue_failure_keeps_new_version_and_never_uses_sql_fallback(): void
    {
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        Bus::fake([SendRegistrationCode::class]);
        $service->issueCode($id);
        $old = $service->read($id)['code_version'];
        $jobs = DB::table('jobs')->count();
        $this->travel(60)->seconds();
        Bus::shouldReceive('dispatch')->once()->withArgs(fn (SendRegistrationCode $job): bool =>
            $job->connection === 'redis' && $job->queue === 'registration-mail'
        )->andThrow(new RuntimeException('Transport details must not escape'));

        try {
            $service->issueCode($id);
            $this->fail('Failed enqueue must be reported.');
        } catch (RuntimeException $error) {
            $this->assertSame('Registration mail could not be queued.', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        $this->assertNotSame($old, $service->read($id)['code_version']);
        $this->assertSame($jobs, DB::table('jobs')->count());
        $this->travelBack();
    }

    public function test_worker_sanitizes_mail_failure_and_does_not_mark_challenge_sent(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $payload = $this->jobPayload($this->queuedCode(0));
        $this->mock(MailEventService::class, function ($mock) use ($payload): void {
            $mock->shouldReceive('sendRegistrationCode')->once()
                ->with('buyer@example.com', $payload['code'])
                ->andThrow(new RuntimeException('SMTP diagnostic with private data'));
        });

        try {
            $this->queuedCode(0)->handle($service);
            $this->fail('Worker must report delivery failure for retry.');
        } catch (RuntimeException $error) {
            $this->assertSame('Registration code delivery failed.', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        $this->assertNull($service->read($id)['code_sent_at']);
    }

    public function test_correct_code_verifies_once_clears_challenge_and_never_creates_user(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $code = $this->jobPayload($this->queuedCode(0))['code'];
        $users = User::count();
        $requests = DB::table('account_email_requests')->count();
        $this->assertSame(['verified' => true, 'expires_in' => 1200], $service->verifyCode($id, $code));
        $draft = $service->read($id);
        $this->assertSame('verified', $draft['state']);
        $this->assertSame(now()->getTimestamp(), $draft['verified_at']);
        $this->assertSame(1200, $draft['expires_at'] - $draft['verified_at']);
        foreach (['code_hash', 'issued_code_hashes', 'code_version', 'code_issued_at', 'code_sent_at'] as $field) {
            $this->assertArrayNotHasKey($field, $draft);
        }
        $this->travel(60)->seconds();
        foreach ([fn () => $service->verifyCode($id, $code), fn () => $service->issueCode($id)] as $action) {
            try {
                $action();
                $this->fail('Verified draft must not reuse or replace its challenge.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('registration_id', $error->errors());
            }
        }
        $this->assertSame($draft['expires_at'], $service->read($id)['expires_at']);
        $this->mock(MailEventService::class, fn ($mock) => $mock->shouldNotReceive('sendRegistrationCode'));
        $this->queuedCode(0)->handle($service);
        $this->assertSame($users, User::count());
        $this->assertSame($requests, DB::table('account_email_requests')->count());
        $this->travel(1140)->seconds();
        $this->assertNull($service->read($id));
        $this->travelBack();
    }

    public function test_wrong_codes_exhaust_budget_across_resend_without_renewing_ttl(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $first = $this->jobPayload($this->queuedCode(0))['code'];
        $wrong = $first === '0000' ? '0001' : '0000';
        $expires = $service->read($id)['expires_at'];
        for ($i = 1; $i <= 3; $i++) {
            try {
                $service->verifyCode($id, $wrong);
                $this->fail('Wrong code accepted.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('code', $error->errors());
            }
            $this->assertSame($i, $service->read($id)['code_attempts']);
            $this->assertSame($expires, $service->read($id)['expires_at']);
        }
        $this->travel(60)->seconds();
        $service->issueCode($id);
        $current = $this->jobPayload($this->queuedCode(1))['code'];
        $this->assertNotSame($first, $current);
        try {
            $service->verifyCode($id, $first);
            $this->fail('Replaced code accepted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('code', $error->errors());
        }
        $this->assertSame(4, $service->read($id)['code_attempts']);
        foreach ([fn () => $service->verifyCode($id, $first), fn () => $service->verifyCode($id, $current), fn () => $service->issueCode($id)] as $action) {
            try {
                $action();
                $this->fail('Exhausted challenge accepted.');
            } catch (HttpException $error) {
                $this->assertSame(429, $error->getStatusCode());
            }
        }
        $this->assertSame(5, $service->read($id)['code_attempts']);
        $this->assertSame('pending', $service->read($id)['state']);
        Bus::assertDispatchedTimes(SendRegistrationCode::class, 2);
        $this->mock(MailEventService::class, fn ($mock) => $mock->shouldNotReceive('sendRegistrationCode'));
        $this->queuedCode(1)->handle($service);
        $this->travelBack();
    }

    public function test_verified_lifetime_cannot_exceed_absolute_deadline(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        config(['registration.max_lifetime_seconds' => 660]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        $service->issueCode($id);
        $code = $this->jobPayload($this->queuedCode(0))['code'];
        $this->travel(599)->seconds();
        $this->assertSame(['verified' => true, 'expires_in' => 61], $service->verifyCode($id, $code));
        $this->travel(61)->seconds();
        $this->assertNull($service->read($id));
        $this->travelBack();
    }

    public function test_verification_rejects_missing_expired_malformed_and_disabled_challenges(): void
    {
        Bus::fake([SendRegistrationCode::class]);
        $service = app(RegistrationDrafts::class);
        $id = $service->create('buyer@example.com', 'password123', 'p1', 't1')['registration_id'];
        try {
            $service->verifyCode($id, '0000');
            $this->fail('Unissued challenge accepted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('registration_id', $error->errors());
        }
        $service->issueCode($id);
        $code = $this->jobPayload($this->queuedCode(0))['code'];
        try {
            $service->verifyCode($id, '12');
            $this->fail('Malformed code accepted.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('code', $error->errors());
        }
        $this->assertSame(0, $service->read($id)['code_attempts']);
        PublicAuthSettings::query()->updateOrCreate(['id' => 1], ['registration_enabled' => false]);
        try {
            $service->verifyCode($id, $code);
            $this->fail('Disabled registration verified.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        PublicAuthSettings::query()->whereKey(1)->update(['registration_enabled' => true]);
        $this->travel(600)->seconds();
        $this->expectException(ValidationException::class);
        $service->verifyCode($id, $code);
    }

    private function queuedCode(int $index): SendRegistrationCode
    {
        return Bus::dispatched(SendRegistrationCode::class)->values()->get($index);
    }

    private function jobPayload(SendRegistrationCode $job): array
    {
        return json_decode(Crypt::decryptString($job->encryptedPayload), true, 512, JSON_THROW_ON_ERROR);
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
