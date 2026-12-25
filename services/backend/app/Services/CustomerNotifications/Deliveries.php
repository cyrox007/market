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
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Доставка должна создаваться в транзакции факта.');
        }
        $now = now();
        CustomerNotificationDelivery::query()->upsert([[
            'event_id' => $event->id, 'channel' => 'mail',
            'contact_digest' => self::digest($order->contact_email),
            'state' => 'pending', 'available_at' => $now,
        ]], ['event_id', 'channel'], ['event_id']);
        $delivery = $event->deliveries()->where('channel', 'mail')->firstOrFail();
        DB::afterCommit(fn () => $this->dispatch((int) $delivery->id));
        return $delivery;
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
        try {
            $event = $claim->event()->with('order')->firstOrFail();
            $order = $event->order;
            if (! $order || $order->user_id !== $event->owner_id || ! $claim->contact_digest
                || ! hash_equals($claim->contact_digest, self::digest($order->contact_email) ?? '')) {
                $this->finish($id, $token, 'skipped', 'recipient_changed');
                return;
            }
            // Подготовка полностью до точки фактического запуска транспорта.
            $prepared = $sender->prepare($event, $order);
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

    private function retry(CustomerNotificationDelivery $claim, string $token, string $reason): void
    {
        CustomerNotificationDelivery::query()->whereKey($claim->id)->where('state', 'processing')->where('lease_token', $token)
            ->update(['state' => $claim->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'reason' => $reason,
                'lease_token' => null, 'lease_until' => null, 'attempt_started_at' => null,
                'available_at' => now()->addSeconds(30 * (2 ** max(0, $claim->attempts - 1)))]);
    }
}
