<?php

namespace App\Services\CustomerNotifications\WebPush;

use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\CustomerPushSubscription;
use App\Models\Order\Order;
use App\Models\User;
use App\Services\CustomerNotifications\Deliveries;
use App\Services\CustomerNotifications\OrderFactApplicability;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PushChannel
{
    public const COOKIE = 'market_push_device';
    public const MAX_DEVICES = 10;
    public const CONSENT_DAYS = 30;

    public static function vapid(): array
    {
        return ['subject' => (string) config('customer_notifications.web_push.subject'),
            'publicKey' => (string) config('customer_notifications.web_push.public_key'),
            'privateKey' => (string) config('customer_notifications.web_push.private_key')];
    }

    public function enabled(): bool
    {
        $vapid = self::vapid();
        return (bool) config('customer_notifications.web_push.enabled')
            && Endpoint::base64url($vapid['publicKey'], 65, true) && Endpoint::base64url($vapid['privateKey'], 32)
            && (str_starts_with($vapid['subject'], 'mailto:') && filter_var(substr($vapid['subject'], 7), FILTER_VALIDATE_EMAIL)
                || str_starts_with($vapid['subject'], 'https://') && filter_var($vapid['subject'], FILTER_VALIDATE_URL));
    }

    private static function digest(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose.':'.$value, (string) config('app.key'));
    }

    public static function sessionScope(int $owner, string $sessionId, int $revision): string
    {
        return self::digest('push-session', $owner.':'.$sessionId.':'.$revision);
    }

    private static function vapidDigest(): string
    {
        return self::digest('push-vapid', self::vapid()['publicKey']);
    }

    public static function deviceDigest(?string $token): ?string
    {
        return $token !== null && preg_match('/\A[0-9a-f]{64}\z/', $token) ? self::digest('push-device', $token) : null;
    }

    public function active(int $owner, ?string $token): ?CustomerPushSubscription
    {
        $digest = self::deviceDigest($token);
        if (! $digest || ! User::whereKey($owner)->where('push_notifications', true)->exists()) { return null; }
        return CustomerPushSubscription::query()->where('user_id', $owner)->where('device_digest', $digest)->where('vapid_digest', self::vapidDigest())->where('expires_at', '>', now())->first();
    }

    /** Explicit consent only. Encrypted endpoint and keys are never returned by the API. */
    public function subscribe(int $owner, ?string $deviceToken, array $data, ?string $sessionId = null, ?string $scope = null): string
    {
        abort_unless($this->enabled(), 404);
        $endpoint = $data['endpoint']; $publicKey = $data['keys']['p256dh']; $authToken = $data['keys']['auth'];
        if (! Endpoint::host($endpoint) || ! Endpoint::base64url($publicKey, 65, true) || ! Endpoint::base64url($authToken, 16)) {
            throw ValidationException::withMessages(['subscription' => 'Неподдерживаемая подписка браузера.']);
        }
        $expires = now()->addDays(self::CONSENT_DAYS);
        if (isset($data['expirationTime'])) {
            $reported = \Illuminate\Support\Carbon::createFromTimestampMs((int) $data['expirationTime']);
            if ($reported->lte(now())) { throw ValidationException::withMessages(['subscription' => 'Срок подписки истёк.']); }
            $expires = $expires->min($reported);
        }
        $deviceToken = self::deviceDigest($deviceToken) ? $deviceToken : bin2hex(random_bytes(32));
        $deviceDigest = self::deviceDigest($deviceToken);
        $endpointDigest = Endpoint::digestForAudience('customer',$endpoint);
        DB::transaction(function () use ($owner, $deviceDigest, $endpointDigest, $endpoint, $publicKey, $authToken, $expires, $sessionId, $scope): void {
            $user = User::query()->whereKey($owner)->lockForUpdate()->firstOrFail();
            if ($sessionId !== null) {
                abort_unless(is_string($scope) && hash_equals(self::sessionScope($owner, $sessionId, (int) $user->push_consent_revision), $scope), 409);
            }
            $user->update(['push_notifications' => true]);
            CustomerPushSubscription::where('user_id', $owner)->where('expires_at', '<=', now())->delete();
            $previous = CustomerPushSubscription::where('device_digest', $deviceDigest)->lockForUpdate()->first();
            $conflict = CustomerPushSubscription::where('endpoint_digest', $endpointDigest)->lockForUpdate()->first();
            if (\Illuminate\Support\Facades\Schema::hasTable('staff_push_subscriptions') && \App\Models\StaffPushSubscription::where('endpoint_digest', Endpoint::digestForAudience('staff',$endpoint))->exists()) {
                throw ValidationException::withMessages(['subscription' => 'Создайте отдельную подписку витрины.']);
            }
            if ($conflict && $conflict->id !== $previous?->id) {
                throw ValidationException::withMessages(['subscription' => 'Создайте новую подписку в браузере.']);
            }
            if ($previous && $previous->user_id !== $owner) { $previous->delete(); $previous = null; }
            if ($previous && $previous->endpoint_digest === $endpointDigest && $previous->vapid_digest === self::vapidDigest() && $previous->public_key === $publicKey && $previous->auth_token === $authToken) {
                $previous->update(['expires_at' => $expires]);
                return; // identical repeat, no duplicate generation/delivery
            }
            if ($previous) { $previous->delete(); }
            if (CustomerPushSubscription::where('user_id', $owner)->count() >= self::MAX_DEVICES) {
                throw ValidationException::withMessages(['subscription' => 'Достигнут предел подписок на устройствах.']);
            }
            CustomerPushSubscription::create(['user_id' => $owner, 'device_digest' => $deviceDigest, 'endpoint_digest' => $endpointDigest,
                'generation' => bin2hex(random_bytes(32)), 'vapid_digest' => self::vapidDigest(), 'endpoint' => $endpoint, 'public_key' => $publicKey, 'auth_token' => $authToken,
                'expires_at' => $expires, 'consented_at' => now()]);
        }, 3);
        return $deviceToken;
    }

    /** Revocation uses the encrypted, unguessable device cookie, never a user-supplied endpoint or user id. */
    public function revokeDevice(?string $deviceToken): void
    {
        if (($digest = self::deviceDigest($deviceToken)) !== null) {
            DB::transaction(fn () => CustomerPushSubscription::where('device_digest', $digest)->lockForUpdate()->first()?->delete(), 3);
        }
    }

    /** Explicit device opt-out also invalidates pending opt-in scopes (including other tabs). */
    public function revokeExplicitly(int $owner, ?string $deviceToken, string $sessionId, string $scope): string
    {
        return DB::transaction(function () use ($owner, $deviceToken, $sessionId, $scope): string {
            $user = User::query()->whereKey($owner)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals(self::sessionScope($owner, $sessionId, (int) $user->push_consent_revision), $scope), 409);
            if (($digest = self::deviceDigest($deviceToken)) !== null) {
                CustomerPushSubscription::where('user_id', $owner)->where('device_digest', $digest)->delete();
            }
            $user->increment('push_consent_revision');
            return self::sessionScope($owner, $sessionId, (int) $user->push_consent_revision);
        }, 3);
    }

    /** Called with the existing account preference update holding the owner row lock. */
    public function revokeAccount(int $owner): void
    {
        CustomerPushSubscription::where('user_id', $owner)->delete();
        User::query()->whereKey($owner)->increment('push_consent_revision');
    }

    public function revokeGeneration(string $generation): void
    {
        DB::transaction(fn () => CustomerPushSubscription::where('generation', $generation)->lockForUpdate()->first()?->delete(), 3);
    }

    public function pruneExpired(): void
    {
        CustomerPushSubscription::where('expires_at', '<=', now())->orderBy('id')->limit(100)->pluck('id')->each(function ($id): void {
            CustomerPushSubscription::whereKey($id)->where('expires_at', '<=', now())->delete();
        });
    }

    /** Same ordering as dispatch: order -> owner -> subscription. Consent and new fact serialized. */
    public function lockedSubscriptions(Order $order): Collection
    {
        if (! $this->enabled() || ! $order->user_id) { return collect(); }
        $owner = User::query()->whereKey($order->user_id)->lockForUpdate()->first();
        if (! $owner || ! $owner->push_notifications) { return collect(); }
        return CustomerPushSubscription::where('user_id', $order->user_id)->where('vapid_digest', self::vapidDigest())->where('expires_at', '>', now())
            ->orderBy('id')->limit(self::MAX_DEVICES)->lockForUpdate()->get();
    }

    private static function recipientKey(CustomerPushSubscription $subscription): string
    {
        return self::digest('push-generation', $subscription->generation);
    }

    public function register(CustomerNotificationEvent $event, Collection $subscriptions): void
    {
        foreach ($subscriptions as $subscription) {
            app(Deliveries::class)->registerPush($event, self::recipientKey($subscription));
        }
    }

    /** Re-check live order, event, consent generation, and expiry under the transport-start transaction. */
    public function prepare(CustomerNotificationDelivery $claim): ?array
    {
        if (! $this->enabled()) { return null; }
        $event = $claim->event()->first();
        $order = $event?->order()->lockForUpdate()->first();
        if (! $event || ! $order || ! $event->owner_id || (int) $order->user_id !== $event->owner_id
            || ! OrderFactApplicability::forOrder($event, $order) || $event->occurred_at->lt(now()->subDay())) { return null; }
        $subscription = $this->lockedSubscriptions($order)->first(fn ($row) => hash_equals(self::recipientKey($row), $claim->recipient_key));
        if (! $subscription || ! Endpoint::host($subscription->endpoint) || $subscription->consented_at->gt($event->occurred_at)) { return null; }
        // Opaque encrypted action conveys no order id, user id, amount, status or other personal data to the push service.
        $action = Crypt::encryptString(json_encode(['event' => (string) $event->id, 'recipient' => $claim->recipient_key], JSON_THROW_ON_ERROR));
        return ['endpoint' => $subscription->endpoint, 'public_key' => $subscription->public_key, 'auth_token' => $subscription->auth_token,
            'generation' => $subscription->generation, 'payload' => json_encode(['v' => 1, 'action' => $action], JSON_THROW_ON_ERROR)];
    }

    /** Navigation never trusts the push payload as authorization. */
    public function resolve(int $owner, ?string $deviceToken, string $action): ?string
    {
        try { $decoded = json_decode(Crypt::decryptString($action), true, flags: JSON_THROW_ON_ERROR); } catch (\Throwable) { return null; }
        $subscription = $this->active($owner, $deviceToken);
        if (! $subscription || ! is_array($decoded) || ! is_string($decoded['event'] ?? null) || ! is_string($decoded['recipient'] ?? null)
            || ! hash_equals(self::recipientKey($subscription), $decoded['recipient'])) { return null; }
        $event = CustomerNotificationEvent::visibleTo($owner)->whereNotNull('order_id')->find($decoded['event']);
        if (! $event || $event->occurred_at->lt(now()->subDay()) || ! $event->deliveries()->where('channel', 'web_push')
            ->where('recipient_key', $decoded['recipient'])->exists()) { return null; }
        return '/orders/'.$event->order_id;
    }
}
