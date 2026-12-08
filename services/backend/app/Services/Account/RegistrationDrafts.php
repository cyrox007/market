<?php

declare(strict_types=1);

namespace App\Services\Account;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * Internal storage only. Never return read() to a public endpoint.
 * The caller must validate input and resolve document versions on the server.
 * Challenge issuance, limits and locked state transitions belong to later steps.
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

    /** For explicit cancellation/cleanup; final consumption needs a separate locked transition. */
    public function forget(#[SensitiveParameter] string $id): bool
    {
        return $this->validId($id) && Cache::store('redis')->forget($this->key($id));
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
