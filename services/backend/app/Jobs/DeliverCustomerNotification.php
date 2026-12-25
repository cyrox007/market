<?php

namespace App\Jobs;

use App\Services\CustomerNotifications\CustomerMailSender;
use App\Services\CustomerNotifications\Deliveries;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DeliverCustomerNotification implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 60;
    public int $uniqueFor = 120;

    public function __construct(public readonly int $deliveryId) {}

    public function uniqueId(): string { return (string) $this->deliveryId; }

    public function handle(Deliveries $deliveries, CustomerMailSender $sender): void
    {
        $deliveries->process($this->deliveryId, $sender);
    }
}
