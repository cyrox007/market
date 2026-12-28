<?php

namespace App\Services\CustomerNotifications;

use App\Jobs\DeliverCustomerNotification;
use App\Models\CustomerNotificationDelivery;
use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** Долговечная доставка: никакой сетевой передачи под блокировкой БД. */
final class Deliveries
{
    public const MAX_ATTEMPTS = 5;
    public const LEASE_SECONDS = 120;

    public function registerMail(CustomerNotificationEvent $event, Order $order): CustomerNotificationDelivery
    {
        return $this->registerMailRecipient($event, $order->contact_email);
    }

    public function registerSupportMail(CustomerNotificationEvent $event): ?CustomerNotificationDelivery
    {
        $recipient = app(SupportReplyMailSender::class)->recipient($event);
        return $recipient === null ? null : $this->registerMailRecipient($event, $recipient);
    }

    private function registerMailRecipient(CustomerNotificationEvent $event, ?string $email): CustomerNotificationDelivery
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Доставка должна создаваться в транзакции факта.');
        }
        $now = now();
        CustomerNotificationDelivery::query()->upsert([[
            'event_id' => $event->id, 'channel' => 'mail', 'recipient_key' => 'legacy',
            'contact_digest' => self::digest($email),
            'state' => 'pending', 'available_at' => $now,
        ]], ['event_id', 'channel', 'recipient_key'], ['event_id']);
        $delivery = $event->deliveries()->where('channel', 'mail')->where('recipient_key', 'legacy')->firstOrFail();
        DB::afterCommit(fn () => $this->dispatch((int) $delivery->id));
        return $delivery;
    }

    public function registerTelegram(CustomerNotificationEvent $event, string $digest): void
    {
        if (DB::transactionLevel() === 0) { throw new LogicException('Telegram delivery must be registered with its event.'); }
        CustomerNotificationDelivery::query()->upsert([[
            'event_id'=>$event->id,'channel'=>'telegram','recipient_key'=>'legacy','contact_digest'=>$digest,'state'=>'pending','available_at'=>now(),
        ]],['event_id','channel','recipient_key'],['event_id']);
        $delivery=$event->deliveries()->where('channel','telegram')->where('recipient_key','legacy')->firstOrFail();
        DB::afterCommit(fn () => $this->dispatch((int)$delivery->id));
    }

    public function registerPush(CustomerNotificationEvent $event, string $recipientKey): void
    {
        if (DB::transactionLevel() === 0) { throw new LogicException('Web Push must be registered with its event.'); }
        CustomerNotificationDelivery::query()->upsert([[
            'event_id' => $event->id, 'channel' => 'web_push', 'recipient_key' => $recipientKey,
            'state' => 'pending', 'available_at' => now(),
        ]], ['event_id', 'channel', 'recipient_key'], ['event_id']);
        $delivery = $event->deliveries()->where('channel', 'web_push')->where('recipient_key', $recipientKey)->firstOrFail();
        DB::afterCommit(fn () => $this->dispatch((int) $delivery->id));
    }

    private static function digest(?string $email): ?string
    {
        return $email ? hash_hmac('sha256', mb_strtolower(trim($email)), (string) config('app.key')) : null;
    }

    public function dispatch(int $id): void
    {
        try {
            DeliverCustomerNotification::dispatch($id)->onConnection(config('queue_workers.connection', 'database'));
        } catch (Throwable $failure) {
            logger()->warning('Не удалось поставить покупательское уведомление в очередь', ['id' => $id, 'failure_type' => $failure::class]);
        }
    }

    public function recover(int $limit = 100): int
    {
        $ids = CustomerNotificationDelivery::query()->whereIn('state', ['pending', 'processing'])
            ->where('available_at', '<=', now())->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->orderBy('id')->limit(max(1, min(500, $limit)))->pluck('id');
        foreach ($ids as $id) {
            $this->dispatch((int) $id);
        }
        return $ids->count();
    }

    public function process(int $id, CustomerMailSender $sender): void
    {
        $claim = $this->claim($id);
        if (! $claim) {
            return;
        }
        $token = $claim->lease_token;
        if ($claim->channel === 'telegram') { $this->processTelegram($claim, $token); return; }
        if ($claim->channel === 'web_push') { $this->processPush($claim, $token); return; }
        if ($claim->channel !== 'mail') { $this->finish($id,$token,'skipped','not_applicable'); return; }
        try {
            $event = $claim->event()->with('order')->firstOrFail();
            if ($event->type === 'support.reply') {
                $sender = app(SupportReplyMailSender::class);
                $recipient = $sender->recipient($event);
                if (! $recipient || ! $claim->contact_digest
                    || ! hash_equals($claim->contact_digest, self::digest($recipient) ?? '')) {
                    $this->finish($id, $token, 'skipped', 'recipient_changed');
                    return;
                }
                $prepared = $sender->prepare($event, $recipient);
            } else {
                $order = $event->order;
                if (! $order || $order->user_id !== $event->owner_id || ! $claim->contact_digest
                    || ! hash_equals($claim->contact_digest, self::digest($order->contact_email) ?? '')) {
                    $this->finish($id, $token, 'skipped', 'recipient_changed');
                    return;
                }
                // Подготовка полностью до точки фактического запуска транспорта.
                $prepared = $sender->prepare($event, $order);
            }
            if ($prepared === null) {
                $this->finish($id, $token, 'skipped', 'not_applicable');
                return;
            }
        } catch (\Illuminate\Database\QueryException) {
            $this->retry($claim, $token, 'prepare_database_error');
            return;
        } catch (Throwable) {
            $this->finish($id, $token, 'failed', 'prepare_error');
            return;
        }
        // Повторные и просроченные задания не могут открыть второй SMTP-сеанс.
        $started = CustomerNotificationDelivery::query()->whereKey($id)->where('state', 'processing')
            ->where('lease_token', $token)->where('lease_until', '>', now())->whereNull('attempt_started_at')
            ->update(['attempt_started_at' => now()]);
        if (! $started) {
            return;
        }
        try {
            $sender->send($prepared);
            $this->finish($id, $token, 'sent', null);
        } catch (SuppressedMail) {
            $this->finish($id, $token, 'skipped', 'not_applicable');
        } catch (ConfirmedNotSent) {
            $this->retry($claim, $token, 'transport_not_started');
        } catch (Throwable) {
            // После начала передачи отсутствие ответа не доказывает непринятие.
            $this->finish($id, $token, 'uncertain', 'transport_outcome_unknown');
        }
    }

    private function processTelegram(CustomerNotificationDelivery $claim, string $token): void
    {
        $channel=app(\App\Services\Telegram\TelegramOrderChannel::class);
        try {
            $prepared=DB::transaction(function () use ($claim,$token,$channel): ?array {
                // The recipient/consent lock and start marker are committed together; no network under locks.
                $prepared=$channel->prepare($claim);
                if (! $prepared) { $this->finish($claim->id,$token,'skipped','recipient_changed'); return null; }
                $started=CustomerNotificationDelivery::query()->whereKey($claim->id)->where('state','processing')
                    ->where('lease_token',$token)->where('lease_until','>',now())->whereNull('attempt_started_at')->update(['attempt_started_at'=>now()]);
                return $started ? $prepared : null;
            },3);
        } catch (\Illuminate\Database\QueryException) {
            $this->retry($claim,$token,'prepare_database_error'); return;
        } catch (Throwable) {
            $this->finish($claim->id,$token,'failed','prepare_error'); return;
        }
        if (! $prepared) { return; }
        try {
            $result=app(\App\Services\Telegram\TelegramTransport::class)->sendMessage($prepared['bot'],$prepared['chat'],$prepared['text']);
            if ($result->status==='sent') { $this->finish($claim->id,$token,'sent',null); return; }
            if ($result->status==='retry') {
                if ($result->retryAfter > 900) { $this->finish($claim->id,$token,'failed','telegram_retry_limit'); return; }
                $this->retry($claim,$token,'transport_not_started',(int)$result->retryAfter); return;
            }
            if ($result->status==='rejected') {
                if ($result->reason==='forbidden') { $channel->blocked($prepared['subject_id'],$prepared['generation']); }
                $this->finish($claim->id,$token,'failed',$result->reason==='forbidden'?'telegram_forbidden':'telegram_rejected'); return;
            }
            $this->finish($claim->id,$token,'uncertain','transport_outcome_unknown');
        } catch (Throwable) {
            $this->finish($claim->id,$token,'uncertain','transport_outcome_unknown');
        }
    }

    private function processPush(CustomerNotificationDelivery $claim, string $token): void
    {
        $channel = app(WebPush\PushChannel::class);
        try {
            $prepared = DB::transaction(function () use ($claim, $token, $channel): ?array {
                $prepared = $channel->prepare($claim);
                if (! $prepared) { $this->finish($claim->id, $token, 'skipped', 'not_applicable'); return null; }
                $started = CustomerNotificationDelivery::query()->whereKey($claim->id)->where('state', 'processing')
                    ->where('lease_token', $token)->where('lease_until', '>', now())->whereNull('attempt_started_at')->update(['attempt_started_at' => now()]);
                return $started ? $prepared : null;
            }, 3);
        } catch (\Illuminate\Database\QueryException) {
            $this->retry($claim, $token, 'prepare_database_error'); return;
        } catch (Throwable) {
            $this->finish($claim->id, $token, 'failed', 'prepare_error'); return;
        }
        if (! $prepared) { return; }
        try {
            $result = app(WebPush\PushTransport::class)->send($prepared);
            if ($result === 'sent') { $this->finish($claim->id, $token, 'sent', null); return; }
            if ($result === 'not_started') { $this->retry($claim, $token, 'transport_not_started'); return; }
            if ($result === 'expired') {
                $channel->revokeGeneration($prepared['generation']);
                $this->finish($claim->id, $token, 'failed', 'push_subscription_expired'); return;
            }
            if ($result === 'rejected') { $this->finish($claim->id, $token, 'failed', 'push_rejected'); return; }
            $this->finish($claim->id, $token, 'uncertain', 'transport_outcome_unknown');
        } catch (Throwable) {
            // No endpoint, provider response, token or key is written to diagnostics.
            $this->finish($claim->id, $token, 'uncertain', 'transport_outcome_unknown');
        }
    }

    private function claim(int $id): ?CustomerNotificationDelivery
    {
        return DB::transaction(function () use ($id): ?CustomerNotificationDelivery {
            $row = CustomerNotificationDelivery::query()->lockForUpdate()->find($id);
            if (! $row || ! in_array($row->state, ['pending', 'processing'], true)
                || $row->available_at->isFuture() || $row->lease_until?->isFuture()) {
                return null;
            }
            if ($row->attempt_started_at) {
                $row->update(['state' => 'uncertain', 'reason' => 'expired_started_lease', 'lease_token' => null, 'lease_until' => null]);
                return null;
            }
            if ($row->attempts >= self::MAX_ATTEMPTS) {
                $row->update(['state' => 'failed', 'reason' => 'attempt_limit', 'lease_token' => null, 'lease_until' => null]);
                return null;
            }
            $row->update(['state' => 'processing', 'attempts' => $row->attempts + 1,
                'lease_token' => (string) Str::uuid(), 'lease_until' => now()->addSeconds(self::LEASE_SECONDS)]);
            return $row;
        });
    }

    private function finish(int $id, string $token, string $state, ?string $reason): void
    {
        CustomerNotificationDelivery::query()->whereKey($id)->where('state', 'processing')->where('lease_token', $token)
            ->update(['state' => $state, 'reason' => $reason, 'lease_token' => null, 'lease_until' => null,
                'sent_at' => $state === 'sent' ? now() : null]);
    }

    private function retry(CustomerNotificationDelivery $claim, string $token, string $reason, int $minimumDelay = 0): void
    {
        CustomerNotificationDelivery::query()->whereKey($claim->id)->where('state', 'processing')->where('lease_token', $token)
            ->update(['state' => $claim->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'reason' => $reason,
                'lease_token' => null, 'lease_until' => null, 'attempt_started_at' => null,
                'available_at' => now()->addSeconds(max($minimumDelay, 30 * (2 ** max(0, $claim->attempts - 1))))]);
    }
}
