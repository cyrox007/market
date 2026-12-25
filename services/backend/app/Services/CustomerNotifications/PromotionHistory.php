<?php

namespace App\Services\CustomerNotifications;

use App\Models\CustomerNotificationEvent;
use App\Models\Mail\MailEvent;
use App\Models\Mail\MailEventLog;
use App\Models\Newsletter\NewsletterSubscriber;
use App\Models\User;

final class PromotionHistory
{
    /** Только после принятия письма транспортом и фиксации прежнего лимита рассылок. */
    public function delivered(MailEvent $event, NewsletterSubscriber $subscriber): void
    {
        $user = User::where('email', $subscriber->email)->where('email_promotions', true)->first();
        if (! $user) { return; }
        $log = MailEventLog::query()->where('mail_event_id', $event->id)->where('recipient_email', $subscriber->email)->where('status', 'sent')->latest('id')->first();
        if (! $log) { return; }
        CustomerNotificationEvent::query()->upsert([[
            'event_key' => 'promotion.offer:'.$log->id, 'owner_id' => $user->id, 'type' => 'promotion.offer', 'schema_version' => 1,
            'title' => 'Акции и предложения', 'body' => 'Магазин отправил вам новое предложение по электронной почте.',
            'occurred_at' => $log->created_at, 'created_at' => now(), 'updated_at' => now(),
        ]], ['event_key'], ['event_key']);
    }
}
