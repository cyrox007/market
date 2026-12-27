<?php

namespace App\Services\StaffNotifications\WebPush;

use App\Models\StaffNotificationEvent;
use App\Services\CustomerNotifications\WebPush\Endpoint;
use Illuminate\Support\Str;

/** Independent from the storefront and mail; an explicit UUID denotes each operating epoch. */
final class StaffPushActivation
{
    public static function vapid(): array
    {
        return ['subject'=>(string) config('staff_notifications.web_push.subject'),
            'publicKey'=>(string) config('staff_notifications.web_push.public_key'),
            'privateKey'=>(string) config('staff_notifications.web_push.private_key')];
    }

    public static function current(): ?string
    {
        $id=config('staff_notifications.web_push.activation_id'); $keys=self::vapid();
        if (config('staff_notifications.web_push.enabled') !== true || ! is_string($id) || ! Str::isUuid($id)
            || ! Endpoint::base64url($keys['publicKey'],65,true) || ! Endpoint::base64url($keys['privateKey'],32)
            || ! (str_starts_with($keys['subject'],'mailto:') && filter_var(substr($keys['subject'],7),FILTER_VALIDATE_EMAIL)
                || str_starts_with($keys['subject'],'https://') && filter_var($keys['subject'],FILTER_VALIDATE_URL))) { return null; }
        // Never allow the staff provider key to be the storefront's application server key.
        if (hash_equals((string) config('customer_notifications.web_push.public_key'),$keys['publicKey'])) { return null; }
        return strtolower($id);
    }

    public static function allowsId(?string $id): bool
    {
        $current=self::current(); return $current !== null && $id !== null && hash_equals($current,$id);
    }

    public static function allows(StaffNotificationEvent $event): bool { return self::allowsId($event->web_push_activation_id); }
}
