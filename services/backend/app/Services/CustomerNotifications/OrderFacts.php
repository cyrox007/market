<?php

namespace App\Services\CustomerNotifications;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use Illuminate\Support\Facades\DB;
use LogicException;

final class OrderFacts
{
    private const TITLES = [
        'order.created' => 'Заказ оформлен',
        'order.awaiting_payment' => 'Ожидается оплата',
        'order.preparing' => 'Заказ готовится',
        'order.assembled' => 'Заказ собран',
        'order.shipped' => 'Заказ отправлен',
        'order.in_transit' => 'Заказ в пути',
        'order.delivered' => 'Заказ получен',
        'order.cancelled' => 'Заказ отменён',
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
        return $type ? $this->register($order, $type, (string) $transition, $previous, $order->status) : null;
    }

    /** Выбор маршрута фиксируется вместе с фактом, даже если его нет для внутреннего статуса. */
    public function manageMail(?CustomerNotificationEvent $event, Order $order, string $group): bool
    {
        if (! config('customer_notifications.mail.'.$group)) { return false; }
        if ($event) { app(Deliveries::class)->registerMail($event, $order); }
        return true;
    }

    /** Вызывается исключительно внутри транзакции реального факта заказа. */
    private function register(Order $order, string $type, string $source, ?string $before, ?string $after): CustomerNotificationEvent
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Факт заказа должен записываться в транзакции заказа.');
        }
        $channel = app(\App\Services\Telegram\TelegramOrderChannel::class);
        // Serialize the optional channel's consent boundary before writing the fact.
        $subject = $channel->enabled() ? $channel->lockedSubjectForOrder($order) : null;
        $key = $type.':'.$order->getKey().':'.$source;
        // Optional Telegram delivery is registered only for a newly recorded fact, never a replay after consent.
        $newForTelegram = $subject && ! CustomerNotificationEvent::query()->where('event_key',$key)->lockForUpdate()->first(['id']);
        $title = self::TITLES[$type];
        $now = now();
        CustomerNotificationEvent::query()->upsert([[
            'event_key' => $key,
            'type' => $type,
            'schema_version' => 1,
            'owner_id' => $order->user_id,
            'order_id' => $order->getKey(),
            'title' => $title,
            'body' => $title.'. Номер заказа: '.$order->number.'.',
            'old_status' => $before,
            'new_status' => $after,
            'occurred_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['event_key'], ['event_key']);
        $event = CustomerNotificationEvent::query()->where('event_key', $key)->firstOrFail();
        if ($newForTelegram) { $channel->register($event, $subject); }
        return $event;
    }
}
