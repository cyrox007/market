<?php

namespace App\Services\CustomerNotifications;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;

interface CustomerMailSender
{
    /** Подготовка без сетевого ввода-вывода; null — доставка неприменима. */
    public function prepare(CustomerNotificationEvent $event, Order $order): ?object;

    /** Передача ровно одного подготовленного письма. */
    public function send(object $prepared): void;
}
