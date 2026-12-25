<?php

namespace App\Events;

use App\Models\Order\Order;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Событие отмены заказа
 * Используется вместо Vanilo\Order\Events\OrderWasCancelled
 * для совместимости с нашей кастомной моделью Order
 */
class OrderCancelled
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    // Очереди прежней версии десериализуются с false.
    public bool $customerMailManaged = false;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public Order $order,
        bool $customerMailManaged = false
    ) {
        $this->customerMailManaged = $customerMailManaged;
    }

    /**
     * Получить заказ (совместимость с Vanilo событиями)
     */
    public function getOrder(): Order
    {
        return $this->order;
    }
}
