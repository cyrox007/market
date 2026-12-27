<?php

namespace App\Services\CustomerNotifications;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Payment\PaymentRefund;
use App\Services\Order\CustomerOrderPresentation;
use Illuminate\Support\Facades\DB;
use LogicException;

final class OrderFacts
{
    private const TITLES = [
        'order.created' => 'Заказ оформлен',
        'order.awaiting_payment' => 'Ожидается оплата',
        'order.preparing' => 'Заказ готовится',
        'order.assembled' => 'Заказ собран',
        'order.shipped' => 'Заказ передан в доставку',
        'order.in_transit' => 'Заказ в пути',
        'order.delivered' => 'Заказ получен',
        'order.cancelled' => 'Заказ отменён',
        'order.paid' => 'Оплата заказа подтверждена',
        'order.cancellation_requested' => 'Заявка на отмену заказа принята',
        'order.cancellation_reviewed' => 'Заявка на отмену заказа рассмотрена',
        'order.refund_confirmed' => 'Возврат по заказу подтверждён',
    ];

    public function created(Order $order): CustomerNotificationEvent
    {
        return $this->register($order, 'order.created', 'created', null, $order->status);
    }

    public function transition(Order $order, int $transition, string $previous): ?CustomerNotificationEvent
    {
        if ($previous === $order->status) {
            return null;
        }
        $type = match ($order->status) {
            'awaiting_payment' => 'order.awaiting_payment',
            'accepted', 'assembling' => in_array($previous, ['accepted', 'assembling'], true) ? null : 'order.preparing',
            'assembled' => 'order.assembled',
            'shipped' => $order->delivery_type === 'delivery' ? 'order.shipped' : null,
            'in_transit' => $order->delivery_type === 'delivery' ? 'order.in_transit' : null,
            'delivered' => 'order.delivered',
            'cancelled' => 'order.cancelled',
            default => null,
        };
        $title = $type === 'order.delivered' && $order->delivery_type === 'delivery' ? 'Заказ доставлен' : null;
        return $type ? $this->register($order, $type, (string) $transition, $previous, $order->status, $title) : null;
    }

    /** Клиентская ось, не критерий готовности заказа к исполнению. Вызывать под блокировкой заказа. */
    public function paymentState(Order $order): array
    {
        return app(CustomerOrderPresentation::class)->present($order->fresh())['payment'];
    }

    public function paymentConfirmed(Order $order, array $before): void
    {
        $after = $this->paymentState($order);
        if (! in_array($before['status'], ['unpaid', 'pay_on_receipt', 'partially_paid'], true)
            || $after['status'] !== 'paid' || $after['amount_paid'] <= $before['amount_paid']) { return; }
        $this->extended($order, 'order.paid', 'full',
            $order->status === 'cancelled'
                ? 'Оплата поступила после отмены. Состояние возврата проверяйте отдельно в карточке заказа.'
                : 'Оплата получена. Актуальное состояние заказа — в карточке.');
    }

    public function cancellationRequested(Order $order, int $requestId): void
    {
        $this->extended($order, 'order.cancellation_requested', (string) $requestId,
            'Мы получили заявку. Заказ пока не отменён.');
    }

    public function cancellationReviewed(Order $order, int $requestId, bool $simultaneousCancellation = false): void
    {
        $this->extended($order, 'order.cancellation_reviewed', (string) $requestId,
            'Состояние заявки видно в карточке заказа. Статус заказа и возврата обновляется отдельно.', ! $simultaneousCancellation);
    }

    /** Только после достоверного результата банка, под блокировкой заказа. */
    public function refundConfirmed(Order $order, PaymentRefund $refund): void
    {
        if (! $refund->isCompleted() || (float) $refund->amount <= 0) { return; }
        if (DB::transactionLevel() === 0) { throw new LogicException('Факт возврата должен записываться в транзакции.'); }
        // Вызывается исключительно после достоверного результата банка / сверки.
        // Подтверждение фиксируется до чтения единой клиентской проекции в той же транзакции.
        if (! data_get($refund->meta, 'customer_notice_confirmed_at')) {
            $refund->update(['meta' => array_merge($refund->meta ?? [], ['customer_notice_confirmed_at' => now()->toISOString()])]);
        }
        $state = $this->paymentState($order);
        if ($state['amount_paid'] <= 0 || $state['amount_refunded'] <= 0) { return; }
        $this->extended($order, 'order.refund_confirmed', (string) $refund->id,
            ($state['amount_refunded'] >= $state['amount_paid'] ? 'Возврат оплаченной суммы подтверждён.' : 'Частичный возврат подтверждён.').
            ' Актуальные суммы доступны в карточке заказа.');
    }

    private function extended(Order $order, string $type, string $source, string $body, bool $mail = true): void
    {
        if (DB::transactionLevel() === 0) { throw new LogicException('Факт заказа должен записываться в транзакции заказа.'); }
        // Входы сериализованы существующей блокировкой заказа. Переключение канала не пересылает старый факт.
        if (CustomerNotificationEvent::where('event_key', $type.':'.$order->getKey().':'.$source)->exists()) { return; }
        $event = $this->register($order, $type, $source, null, null, body: $body);
        if ($mail) { $this->manageMail($event, $order, 'extended'); }
    }

    /** Выбор маршрута фиксируется вместе с фактом, даже если его нет для внутреннего статуса. */
    public function manageMail(?CustomerNotificationEvent $event, Order $order, string $group): bool
    {
        if (! config('customer_notifications.mail.'.$group)) { return false; }
        if ($event) { app(Deliveries::class)->registerMail($event, $order); }
        return true;
    }

    /** Вызывается исключительно внутри транзакции реального факта заказа. */
    private function register(Order $order, string $type, string $source, ?string $before, ?string $after, ?string $title = null, ?string $body = null): CustomerNotificationEvent
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Факт заказа должен записываться в транзакции заказа.');
        }
        $channel = app(\App\Services\Telegram\TelegramOrderChannel::class);
        // Serialize the optional channel's consent boundary before writing the fact.
        $subject = $channel->enabled() ? $channel->lockedSubjectForOrder($order) : null;
        $key = $type.':'.$order->getKey().':'.$source;
        // Optional Telegram delivery is registered only for a newly recorded fact, never a replay after consent.
        $push = app(WebPush\PushChannel::class);
        $subscriptions = $push->lockedSubscriptions($order);
        $newForOptional = ($subject || $subscriptions->isNotEmpty()) && ! CustomerNotificationEvent::query()->where('event_key',$key)->lockForUpdate()->first(['id']);
        $newForTelegram = $subject && $newForOptional;
        $title ??= self::TITLES[$type];
        $now = now();
        CustomerNotificationEvent::query()->upsert([[
            'event_key' => $key,
            'type' => $type,
            'schema_version' => 1,
            'owner_id' => $order->user_id,
            'order_id' => $order->getKey(),
            'title' => $title,
            'body' => ($body ?? $title.'.').' Номер заказа: '.$order->number.'.',
            'old_status' => $before,
            'new_status' => $after,
            'occurred_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['event_key'], ['event_key']);
        $event = CustomerNotificationEvent::query()->where('event_key', $key)->firstOrFail();
        if ($newForTelegram) { $channel->register($event, $subject); }
        if ($newForOptional && $subscriptions->isNotEmpty()) { $push->register($event, $subscriptions); }
        return $event;
    }
}
