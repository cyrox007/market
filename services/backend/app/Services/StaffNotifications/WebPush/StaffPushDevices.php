<?php

namespace App\Services\StaffNotifications\WebPush;

use App\Models\StaffNotificationEvent;
use App\Models\StaffPushSubscription;
use App\Models\User;
use App\Services\CustomerNotifications\WebPush\Endpoint;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Separate administrative device grants (never the customer preference or device table). */
final class StaffPushDevices
{
    public const COOKIE='market_staff_push_device';
    public const MAX_DEVICES=10;
    public const CONSENT_DAYS=30;

    private static function digest(string $purpose,string $value): string
    { return hash_hmac('sha256','staff-push-'.$purpose.':'.$value,(string) config('app.key')); }

    public static function deviceDigest(?string $token): ?string
    { return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/',$token) ? self::digest('device',$token) : null; }

    public static function scope(int $owner,string $session,int $revision): string
    { return self::digest('scope',$owner.':'.$session.':'.$revision); }

    private static function vapidDigest(): string { return self::digest('vapid',StaffPushActivation::vapid()['publicKey']); }
    public static function recipientKey(StaffPushSubscription $device): string { return self::digest('generation',$device->generation); }

    public function maySubscribe(User $user): bool
    {
        $access=app(StaffNotificationAccess::class);
        foreach (app(Registry::class)->events() as $type) {
            if ($type instanceof \App\Services\StaffNotifications\LinksStaffNotificationTarget && $access->allowsPreferences($type,$user)) return true;
        }
        return false;
    }

    public function active(int $owner,?string $token): ?StaffPushSubscription
    {
        $digest=self::deviceDigest($token); $activation=StaffPushActivation::current();
        if (! $digest || ! $activation) return null;
        return StaffPushSubscription::where('user_id',$owner)->where('device_digest',$digest)->where('activation_id',$activation)
            ->where('vapid_digest',self::vapidDigest())->where('expires_at','>',now())->first();
    }

    public function currentGeneration(int $owner,string $generation): ?StaffPushSubscription
    {
        $activation=StaffPushActivation::current();
        if (! $activation || ! preg_match('/\A[0-9a-f]{64}\z/',$generation)) return null;
        return StaffPushSubscription::where('user_id',$owner)->where('generation',$generation)->where('activation_id',$activation)
            ->where('vapid_digest',self::vapidDigest())->where('expires_at','>',now())->first();
    }

    public function countActive(int $owner): int
    {
        return StaffPushSubscription::where('user_id',$owner)->where('expires_at','>',now())->count();
    }

    public function subscribe(int $owner,?string $deviceToken,array $data,string $session,string $scope): string
    {
        $activation=StaffPushActivation::current(); abort_unless($activation,404);
        $endpoint=$data['endpoint']; $public=$data['keys']['p256dh']; $auth=$data['keys']['auth'];
        if (! Endpoint::host($endpoint) || ! Endpoint::base64url($public,65,true) || ! Endpoint::base64url($auth,16)) {
            throw ValidationException::withMessages(['subscription'=>'Неподдерживаемая подписка браузера.']);
        }
        $expires=now()->addDays(self::CONSENT_DAYS);
        if (isset($data['expirationTime'])) {
            $reported=\Illuminate\Support\Carbon::createFromTimestampMs((int)$data['expirationTime']);
            if ($reported->lte(now())) throw ValidationException::withMessages(['subscription'=>'Срок подписки истёк.']);
            $expires=$expires->min($reported);
        }
        $deviceToken=self::deviceDigest($deviceToken)?$deviceToken:bin2hex(random_bytes(32));
        $deviceDigest=self::deviceDigest($deviceToken); $endpointDigest=Endpoint::digestForAudience('staff',$endpoint);
        DB::transaction(function () use ($owner,$session,$scope,$deviceDigest,$endpointDigest,$endpoint,$public,$auth,$expires,$activation): void {
            $user=User::query()->lockForUpdate()->findOrFail($owner);
            abort_unless($this->maySubscribe($user) && StaffPushActivation::allowsId($activation),403);
            abort_unless(hash_equals(self::scope($owner,$session,(int)$user->staff_push_consent_revision),$scope),409);
            StaffPushSubscription::where('user_id',$owner)->where('expires_at','<=',now())->delete();
            $previous=StaffPushSubscription::where('device_digest',$deviceDigest)->lockForUpdate()->first();
            $conflict=StaffPushSubscription::where('endpoint_digest',$endpointDigest)->lockForUpdate()->first();
            if ($conflict && $conflict->id !== $previous?->id) throw ValidationException::withMessages(['subscription'=>'Создайте новую подписку в браузере.']);
            // Same native endpoint must not also be enrolled for storefront notifications.
            $customerDigest=Endpoint::digestForAudience('customer',$endpoint);
            if (\App\Models\CustomerPushSubscription::where('endpoint_digest',$customerDigest)->exists()) throw ValidationException::withMessages(['subscription'=>'Используйте отдельную подписку админки.']);
            if ($previous && $previous->user_id!==$owner) { $previous->delete(); $previous=null; }
            if ($previous && $previous->endpoint_digest===$endpointDigest && $previous->activation_id===$activation
                && $previous->vapid_digest===self::vapidDigest() && $previous->public_key===$public && $previous->auth_token===$auth) {
                $previous->update(['expires_at'=>$expires]); return;
            }
            if ($previous) $previous->delete();
            if ($this->countActive($owner)>=self::MAX_DEVICES) throw ValidationException::withMessages(['subscription'=>'Достигнут предел подписок на устройствах.']);
            StaffPushSubscription::create(['user_id'=>$owner,'device_digest'=>$deviceDigest,'endpoint_digest'=>$endpointDigest,
                'generation'=>bin2hex(random_bytes(32)),'activation_id'=>$activation,'vapid_digest'=>self::vapidDigest(),
                'endpoint'=>$endpoint,'public_key'=>$public,'auth_token'=>$auth,'expires_at'=>$expires,'consented_at'=>StaffNotificationClock::databaseTimestamp()]);
        },3);
        return $deviceToken;
    }

    public function revokeDevice(?string $token): void
    { if (($digest=self::deviceDigest($token))!==null) DB::transaction(fn()=>StaffPushSubscription::where('device_digest',$digest)->lockForUpdate()->first()?->delete(),3); }

    public function revokeGeneration(string $generation): void
    { DB::transaction(fn()=>StaffPushSubscription::where('generation',$generation)->lockForUpdate()->first()?->delete(),3); }

    public function revokeExplicitly(int $owner,?string $token,string $session,string $scope,bool $all): string
    {
        return DB::transaction(function () use($owner,$token,$session,$scope,$all): string {
            $user=User::query()->whereKey($owner)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals(self::scope($owner,$session,(int)$user->staff_push_consent_revision),$scope),409);
            if ($all) StaffPushSubscription::where('user_id',$owner)->delete();
            elseif (($digest=self::deviceDigest($token))!==null) StaffPushSubscription::where('user_id',$owner)->where('device_digest',$digest)->delete();
            $user->increment('staff_push_consent_revision');
            return self::scope($owner,$session,(int)$user->staff_push_consent_revision);
        },3);
    }

    /** Called under StaffNotificationSubscriptions' current owner guard. UTC database clock, no retroactive enroll. */
    public function lockedForEvent(StaffNotificationEvent $event,User $recipient): Collection
    {
        $registered=StaffNotificationClock::eventRegisteredAt($event);
        if (! StaffPushActivation::allows($event) || ! $registered || $registered->lt(now()->subDay())) return collect();
        return StaffPushSubscription::where('user_id',$recipient->id)->where('activation_id',StaffPushActivation::current())
            ->where('vapid_digest',self::vapidDigest())->where('expires_at','>',now())
            ->orderBy('id')->limit(self::MAX_DEVICES)->sharedLock()->get()->filter(fn($row)=>$registered->greaterThan(\Carbon\CarbonImmutable::parse($row->getRawOriginal('consented_at'),'UTC')));
    }

    public function prune(): void
    {
        // Bounded removal of expired devices and devices belonging to accounts no longer admitted to the panel.
        $query=StaffPushSubscription::query()->where(fn($q)=>$q->where('expires_at','<=',now())->orWhereNotIn('user_id',User::query()->staffCandidates()->select('users.id')));
        $ids=(clone $query)->orderBy('id')->limit(100)->pluck('id');
        if ($ids->isNotEmpty()) $query->whereIn('id',$ids)->delete();
    }
}
