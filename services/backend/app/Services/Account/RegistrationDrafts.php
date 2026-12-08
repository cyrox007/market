<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Jobs\SendRegistrationCode;
use App\Models\Settings\PublicAuthSettings;
use App\Services\Mail\MailEventService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * Internal storage only. Never return read() to a public endpoint.
 * The caller must validate input and resolve document versions on the server.
 * Public endpoints and attempt-independent limits belong to later steps.
 */
final class RegistrationDrafts
{
    private const PREFIX = 'registration:draft:';

    public function create(
        string $email,
        #[SensitiveParameter] string $password,
        string $privacyVersion,
        string $termsVersion,
    ): array {
        if (trim($privacyVersion) === '' || trim($termsVersion) === '') {
            throw new InvalidArgumentException('Registration consent versions are required.');
        }

        $now = now()->getTimestamp();
        $maximum = (int) config('registration.max_lifetime_seconds');
        $pending = (int) config('registration.pending_ttl_seconds');
        if ($pending <= 0 || $maximum < $pending) {
            throw new RuntimeException('Invalid registration expiry configuration.');
        }

        $id = bin2hex(random_bytes(32));
        $draft = [
            'state' => 'pending',
            'email' => AccountEmail::normalize($email),
            'password_hash' => Hash::make($password),
            'consents' => [
                'privacy_version' => $privacyVersion,
                'terms_version' => $termsVersion,
                'accepted_at' => $now,
            ],
            'created_at' => $now,
            'expires_at' => $now + $pending,
            'deadline_at' => $now + $maximum,
            'verified_at' => null,
            'code_attempts' => 0,
        ];

        // Explicit Redis store: changing CACHE_STORE must never send drafts to SQL.
        // Authenticated encryption also protects the email and consent metadata at rest.
        $stored = Cache::store('redis')->add(
            $this->key($id),
            Crypt::encryptString(json_encode($draft, JSON_THROW_ON_ERROR)),
            $pending,
        );

        if (! $stored) {
            throw new RuntimeException('Registration draft could not be stored.');
        }

        return ['registration_id' => $id, 'expires_in' => $pending];
    }

    /** Internal server-side data, including the password hash. */
    public function read(#[SensitiveParameter] string $id): ?array
    {
        if (! $this->validId($id)) {
            return null;
        }

        $payload = Cache::store('redis')->get($this->key($id));
        if ($payload === null) {
            return null;
        }
        if (! is_string($payload)) {
            throw new RuntimeException('Invalid registration draft payload.');
        }

        $draft = json_decode(Crypt::decryptString($payload), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($draft) || ! is_int($draft['expires_at'] ?? null) || ! is_int($draft['deadline_at'] ?? null)) {
            throw new RuntimeException('Invalid registration draft payload.');
        }

        $now = now()->getTimestamp();

        return $now >= min($draft['expires_at'], $draft['deadline_at']) ? null : $draft;
    }

    /** Issue the first challenge or replace it. Never return the code to a caller. */
    public function issueCode(#[SensitiveParameter] string $id): array
    {
        $this->assertValidId($id);

        return $this->locked($id, function () use ($id): array {
            if (! PublicAuthSettings::current()->registration_enabled) {
                throw new HttpException(403, 'Регистрация временно отключена.');
            }

            $draft = $this->read($id);
            if ($draft === null || $draft['state'] !== 'pending') {
                $this->invalidDraft();
            }

            $this->assertAttemptsAvailable($draft);

            $now = now()->getTimestamp();
            $cooldown = (int) config('registration.resend_cooldown_seconds');
            $ttl = (int) config('registration.pending_ttl_seconds');
            if ($cooldown <= 0 || $ttl <= 0) {
                throw new RuntimeException('Invalid registration challenge configuration.');
            }
            $retry = ($draft['code_issued_at'] ?? 0) + $cooldown - $now;
            if (isset($draft['code_issued_at']) && $retry > 0) {
                throw new HttpException(429, 'Повторите отправку позже.', null, ['Retry-After' => (string) $retry]);
            }

            // Do not recycle a code previously issued for this attempt.
            // Only keyed digests, not plaintext codes, are kept in the draft.
            $history = $draft['issued_code_hashes'] ?? [];
            $code = null;
            for ($i = 0; $i < 100; $i++) {
                $candidate = sprintf('%04d', random_int(0, 9999));
                $digest = $this->codeDigest($id, $candidate);
                if (! in_array($digest, $history, true)) {
                    $code = $candidate;
                    break;
                }
            }
            if ($code === null) {
                throw new RuntimeException('Registration code space exhausted.');
            }

            $draft['code_hash'] = $digest;
            $draft['issued_code_hashes'] = [...$history, $digest];
            $draft['code_version'] = bin2hex(random_bytes(16));
            $draft['code_issued_at'] = $now;
            $draft['code_sent_at'] = null;
            $draft['code_attempts'] = (int) ($draft['code_attempts'] ?? 0);
            $draft['expires_at'] = min($now + $ttl, $draft['deadline_at']);
            $this->save($id, $draft);

            // Persist first: a delayed worker must see the current challenge.
            // On an ambiguous enqueue failure never restore the previous version.
            try {
                Bus::dispatch(new SendRegistrationCode($id, $draft['code_version'], $code));
            } catch (Throwable) {
                throw new RuntimeException('Registration mail could not be queued.');
            }

            return [
                'expires_in' => max(0, $draft['expires_at'] - now()->getTimestamp()),
                'resend_after' => $cooldown,
            ];
        });
    }

    /** Called only by the encrypted Redis job. Stale/expired jobs are no-ops. */
    public function sendCurrentCode(
        #[SensitiveParameter] string $id,
        string $version,
        #[SensitiveParameter] string $code,
    ): void {
        if (! $this->validId($id) || preg_match('/\A[0-9]{4}\z/', $code) !== 1) {
            return;
        }

        $this->locked($id, function () use ($id, $version, $code): void {
            $draft = $this->read($id);
            if ($draft === null || $draft['state'] !== 'pending'
                || ($draft['code_version'] ?? null) !== $version
                || ! isset($draft['code_hash'])
                || ! hash_equals($draft['code_hash'], $this->codeDigest($id, $code))
                || ($draft['code_attempts'] ?? 0) >= $this->maxCodeAttempts()
                || isset($draft['code_sent_at'])
                || ! PublicAuthSettings::current()->registration_enabled) {
                return;
            }

            // Serialize sending and replacement. The job timeout must be shorter
            // than the lock lease; SMTP transport must also have a bounded timeout.
            if (! app(MailEventService::class)->sendRegistrationCode($draft['email'], $code)) {
                throw new RuntimeException('Registration mail is unavailable.');
            }

            if (now()->getTimestamp() < min($draft['expires_at'], $draft['deadline_at'])) {
                $draft['code_sent_at'] = now()->getTimestamp();
                $this->save($id, $draft);
            }
        });
    }

    /** Verify the current challenge once; never create a user here. */
    public function verifyCode(
        #[SensitiveParameter] string $id,
        #[SensitiveParameter] string $code,
    ): array {
        $this->assertValidId($id);
        if (preg_match('/\A[0-9]{4}\z/', $code) !== 1) {
            throw ValidationException::withMessages(['code' => 'Введите четырёхзначный код.']);
        }

        return $this->locked($id, function () use ($id, $code): array {
            if (! PublicAuthSettings::current()->registration_enabled) {
                throw new HttpException(403, 'Регистрация временно отключена.');
            }

            $draft = $this->read($id);
            if ($draft === null || $draft['state'] !== 'pending' || ! isset($draft['code_hash'], $draft['code_version'])) {
                $this->invalidDraft();
            }
            $this->assertAttemptsAvailable($draft);

            if (! hash_equals($draft['code_hash'], $this->codeDigest($id, $code))) {
                $draft['code_attempts'] = (int) ($draft['code_attempts'] ?? 0) + 1;
                // Keep the original deadline: wrong guesses never renew TTL.
                $this->save($id, $draft);
                $this->assertAttemptsAvailable($draft);
                throw ValidationException::withMessages(['code' => 'Неверный код подтверждения.']);
            }

            $ttl = (int) config('registration.verified_ttl_seconds');
            if ($ttl <= 0) {
                throw new RuntimeException('Invalid verified registration lifetime.');
            }
            $now = now()->getTimestamp();
            $draft['state'] = 'verified';
            $draft['verified_at'] = $now;
            $draft['expires_at'] = min($now + $ttl, $draft['deadline_at']);
            unset($draft['code_hash'], $draft['issued_code_hashes'], $draft['code_version'], $draft['code_issued_at'], $draft['code_sent_at']);
            $this->save($id, $draft);

            return ['verified' => true, 'expires_in' => max(0, $draft['expires_at'] - now()->getTimestamp())];
        });
    }

    /** Сохраняет результат в MySQL до удаления подтверждённого черновика. */
    public function complete(#[SensitiveParameter] string $id, \Closure $createUser): \App\Models\User
    {
        $this->assertValidId($id);

        return $this->locked($id, function () use ($id, $createUser): \App\Models\User {
            $draft = $this->read($id);
            if ($draft === null || $draft['state'] !== 'verified') {
                $this->invalidDraft();
            }

            $user = DB::transaction(fn () => $createUser($draft));
            Cache::store('redis')->forget($this->key($id));

            return $user;
        });
    }

    private function maxCodeAttempts(): int
    {
        $limit = (int) config('registration.max_code_attempts');
        if ($limit <= 0) {
            throw new RuntimeException('Invalid registration attempt limit.');
        }

        return $limit;
    }

    private function assertAttemptsAvailable(#[SensitiveParameter] array $draft): void
    {
        if ((int) ($draft['code_attempts'] ?? 0) >= $this->maxCodeAttempts()) {
            throw new HttpException(429, 'Лимит попыток исчерпан. Начните регистрацию заново.');
        }
    }

    private function codeDigest(#[SensitiveParameter] string $id, #[SensitiveParameter] string $code): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new RuntimeException('Registration code key is missing.');
        }

        return hash_hmac('sha256', 'registration-code:v1:'.$id.':'.$code, $key);
    }

    private function save(#[SensitiveParameter] string $id, #[SensitiveParameter] array $draft): void
    {
        $remaining = min($draft['expires_at'], $draft['deadline_at']) - now()->getTimestamp();
        if ($remaining <= 0) {
            $this->invalidDraft();
        }

        if (! Cache::store('redis')->put(
            $this->key($id),
            Crypt::encryptString(json_encode($draft, JSON_THROW_ON_ERROR)),
            $remaining,
        )) {
            throw new RuntimeException('Registration draft could not be updated.');
        }
    }

    private function locked(#[SensitiveParameter] string $id, \Closure $callback): mixed
    {
        return Cache::store('redis')->lock($this->key($id).':lock', 60)->block(3, $callback);
    }

    private function assertValidId(#[SensitiveParameter] string $id): void
    {
        if (! $this->validId($id)) {
            $this->invalidDraft();
        }
    }

    private function invalidDraft(): never
    {
        throw ValidationException::withMessages([
            'registration_id' => 'Попытка регистрации недействительна или срок её действия истёк.',
        ]);
    }

    /** Cancellation uses the same lock as updates, preventing resurrection. */
    public function forget(#[SensitiveParameter] string $id): bool
    {
        return $this->validId($id) && $this->locked($id, fn (): bool => Cache::store('redis')->forget($this->key($id)));
    }

    private function validId(#[SensitiveParameter] string $id): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $id) === 1;
    }

    private function key(#[SensitiveParameter] string $id): string
    {
        return self::PREFIX.hash('sha256', $id);
    }
}
