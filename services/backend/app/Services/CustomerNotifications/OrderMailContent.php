<?php

namespace App\Services\CustomerNotifications;

use App\Models\Order\Order;

/** Общие переменные прежних писем; шаблоны и возможности гостя не дублируются. */
final class OrderMailContent
{
    public static function created(Order $order): array
    {
        return [
            'order_number' => $order->number,
            'order_id' => $order->id,
            'order_total' => number_format((float) $order->total, 2, '.', ' ') . ' ₽',
            'order_subtotal' => number_format((float) $order->subtotal, 2, '.', ' ') . ' ₽',
            'order_delivery_cost' => number_format((float) $order->delivery_cost, 2, '.', ' ') . ' ₽',
            'order_assembly_cost' => number_format((float) $order->assembly_cost, 2, '.', ' ') . ' ₽',
            'order_status' => $order->getStatusLabel(),
            'contact_name' => $order->contact_name,
            'contact_phone' => $order->contact_phone,
            'contact_email' => $order->contact_email,
            'delivery_type' => $order->delivery_type === 'delivery' ? 'Доставка' : 'Самовывоз',
            'payment_method' => self::paymentLabel($order->payment_method),
            'order_date' => $order->created_at->format('d.m.Y H:i'),
        ];
    }

    public static function transition(Order $order, string $oldStatus, string $newStatus): array
    {
        return ['order_number' => $order->number, 'order_id' => $order->id,
            'old_status' => self::statusLabel($oldStatus), 'new_status' => self::statusLabel($newStatus),
            'order_total' => number_format((float) $order->total, 2, '.', ' ') . ' ₽', 'contact_name' => $order->contact_name];
    }

    public static function cancelled(Order $order): array
    {
        return ['order_number' => $order->number, 'order_id' => $order->id,
            'order_total' => number_format((float) $order->total, 2, '.', ' ') . ' ₽', 'contact_name' => $order->contact_name,
            'order_date' => $order->created_at->format('d.m.Y H:i')];
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'new' => 'Новый', 'accepted' => 'Принят', 'assembled' => 'Собран', 'shipped' => 'Отправлен',
            'in_transit' => 'В пути', 'delivered' => 'Доставлен', 'cancelled' => 'Отменен', default => $status,
        };
    }

    public static function paymentLabel(?string $method): string
    {
        return match ($method) { 'card' => 'Карта', 'cash' => 'Наличные', 'installment' => 'Рассрочка', default => $method ?? 'Не указано' };
    }
}
