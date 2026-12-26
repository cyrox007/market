<?php

namespace App\Services\CustomerNotifications;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;

/**
 * Delivery applicability of the persisted OrderFacts contract.
 * Do not interpret independently recorded facts as order status transitions.
 */
final class OrderFactApplicability
{
    public static function forOrder(CustomerNotificationEvent $event, Order $order): bool
    {
        if ($event->type === 'order.created') { return true; }

        // The extended lifecycle facts (#312) carry no status transition.
        if (in_array($event->type, ['order.paid', 'order.refund_confirmed', 'order.cancellation_requested', 'order.cancellation_reviewed'], true)) {
            if ($event->old_status !== null || $event->new_status !== null) { return false; }
            return match ($event->type) {
                'order.cancellation_requested' => ! in_array($order->status, ['cancelled', 'delivered'], true)
                    && $order->cancellationRequest()->whereIn('status', ['new', 'review'])->exists(),
                // A simultaneous actual cancellation already has its own terminal fact.
                'order.cancellation_reviewed' => $order->status !== 'cancelled'
                    && $order->cancellationRequest()->where('status', 'resolved')->exists(),
                default => true,
            };
        }

        // Ordinary status events remain subject to the live status, including preparing's two states.
        if ($event->type === 'order.preparing') {
            return in_array($event->new_status, ['accepted', 'assembling'], true)
                && in_array($order->status, ['accepted', 'assembling'], true);
        }
        $expected = match ($event->type) {
            'order.awaiting_payment' => 'awaiting_payment',
            'order.assembled' => 'assembled',
            'order.shipped' => 'shipped',
            'order.in_transit' => 'in_transit',
            'order.delivered' => 'delivered',
            'order.cancelled' => 'cancelled',
            default => null,
        };
        return $expected !== null && $event->new_status === $expected && $order->status === $expected;
    }
}
