<?php

namespace App\Services\StaffNotifications\WebPush;

use App\Models\StaffNotificationDelivery;
use App\Models\StaffNotificationEvent;
use App\Models\StaffPushSubscription;
use App\Models\User;
use App\Services\CustomerNotifications\WebPush\PushTransport;
use App\Services\StaffNotifications\DescribesStaffNotificationChannel;
use App\Services\StaffNotifications\DeviceDeliveryChannel;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\LinksStaffNotificationTarget;
use App\Services\StaffNotifications\PermanentDeliveryFailure;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\RetryableDeliveryFailure;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationClock;
use App\Services\StaffNotifications\StaffNotificationLinks;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use App\Services\StaffNotifications\SuppressedDelivery;
use Illuminate\Support\Facades\Crypt;

final class StaffPushDeliveryChannel implements DeviceDeliveryChannel, DescribesStaffNotificationChannel
{
    public function __construct(private StaffPushDevices $devices,private StaffNotificationLinks $links,private StaffNotificationAccess $access) {}
    public function name(): string { return 'web_push'; }
    public function preferenceLabel(): string { return 'Push в браузере админки'; }
    public function systemAvailable(): bool { return StaffPushActivation::current() !== null; }

    public function recipientKeys(StaffNotificationEvent $event,User $recipient,EventType $type): array
    {
        if (! $type instanceof LinksStaffNotificationTarget || ! StaffPushActivation::allows($event)) return [];
        return $this->devices->lockedForEvent($event,$recipient)->map(fn(StaffPushSubscription $row)=>StaffPushDevices::recipientKey($row))->values()->all();
    }

    private function device(StaffNotificationEvent $event,User $recipient,string $key): ?StaffPushSubscription
    { return $this->devices->lockedForEvent($event,$recipient)->first(fn($row)=>hash_equals(StaffPushDevices::recipientKey($row),$key)); }

    public function acceptsDevice(StaffNotificationEvent $event,User $recipient,EventType $type,string $key): bool
    {
        return $type instanceof LinksStaffNotificationTarget && StaffPushActivation::allows($event)
            && $this->device($event,$recipient,$key) !== null;
    }

    public function prepareDevice(StaffNotificationEvent $event,User $recipient,EventType $type,string $key,string $notificationId): ?array
    {
        // Both existing event ACL and background resource target policy must still allow the actual object.
        if (! $this->acceptsDevice($event,$recipient,$type,$key) || $this->links->absoluteFor($event,$recipient)===null) return null;
        $device=$this->device($event,$recipient,$key);
        if (! $device) return null;
        $action=Crypt::encryptString(json_encode(['audience'=>'staff','notification'=>$notificationId,'recipient'=>$key],JSON_THROW_ON_ERROR));
        return ['endpoint'=>$device->endpoint,'public_key'=>$device->public_key,'auth_token'=>$device->auth_token,
            'payload'=>json_encode(['v'=>1,'action'=>$action],JSON_THROW_ON_ERROR),
            'activation_id'=>$event->web_push_activation_id,'generation'=>$device->generation,'recipient_key'=>$key,'event_id'=>(int)$event->id];
    }

    public function send(User $recipient,array $message,string $deliveryKey): void
    {
        // Additional just-before-transport check after the shared outbox start marker.
        $device=$this->devices->currentGeneration((int)$recipient->id,$message['generation'] ?? '');
        $event=StaffNotificationEvent::find($message['event_id'] ?? 0);
        $fresh=$this->access->freshRecipient($recipient);
        if (! $device || ! $event || ! $fresh || ! StaffPushActivation::allowsId($message['activation_id'] ?? null)
            || ! $this->access->allowsEvent($event,$fresh) || $this->links->absoluteFor($event,$fresh)===null) {
            throw new SuppressedDelivery('Допуск служебного Push отозван.');
        }
        $type=app(Registry::class)->event($event->type);
        $preferences=app(StaffNotificationSubscriptions::class);
        if (! $preferences->channelAllowedForEvent($preferences->deliveryPreferencesForRecipient($fresh,$event->type),'web_push',false,
            StaffNotificationClock::eventRegisteredAt($event),$type->definition()['subscribed'] ?? true)) {
            throw new SuppressedDelivery('Подписка служебного Push отозвана.');
        }
        // Same RFC8291/VAPID transport as #281, but staff VAPID is independent.
        $result=app(PushTransport::class)->send(['endpoint'=>$message['endpoint'],'public_key'=>$message['public_key'],'auth_token'=>$message['auth_token'],
            'payload'=>$message['payload'],'vapid'=>StaffPushActivation::vapid()]);
        if ($result==='sent') return;
        if ($result==='expired') { $this->devices->revokeGeneration($message['generation']); throw new PermanentDeliveryFailure('Подписка истекла.'); }
        if ($result==='not_started') throw new RetryableDeliveryFailure('Транспорт не запущен.');
        if ($result==='rejected') throw new PermanentDeliveryFailure('Транспорт отклонил Push.');
        throw new \RuntimeException('Исход служебного Push неизвестен.');
    }

    public function resolve(User $recipient,?string $token,string $action): ?string
    {
        try { $decoded=json_decode(Crypt::decryptString($action),true,flags:JSON_THROW_ON_ERROR); } catch (\Throwable) { return null; }
        $device=$this->devices->active((int)$recipient->id,$token);
        if (! $device || ! is_array($decoded) || ($decoded['audience'] ?? null)!=='staff' || ! is_string($decoded['notification'] ?? null)
            || ! is_string($decoded['recipient'] ?? null) || ! hash_equals(StaffPushDevices::recipientKey($device),$decoded['recipient'])) return null;
        $notification=$recipient->notifications()->whereNotNull('staff_event_id')->find($decoded['notification']);
        $event=$notification ? StaffNotificationEvent::find($notification->staff_event_id) : null;
        $registered=$event ? StaffNotificationClock::eventRegisteredAt($event) : null;
        if (! $event || $event->type!==$notification->type || ! $registered || $registered->lt(now()->subDay())
            || ! StaffPushActivation::allows($event) || ! StaffNotificationDelivery::where('notification_id',$notification->id)
                ->where('channel','web_push')->where('recipient_key',$decoded['recipient'])->exists()) return null;
        $path=$this->links->relativeFor($event,$recipient);
        return is_string($path) && str_starts_with($path,'/office/') && ! str_starts_with($path,'//') ? $path : null;
    }
}
