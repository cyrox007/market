<?php

namespace App\Jobs;

use App\Services\SupportChat\BehaviorObservation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Необязательный, ограниченный по времени снимок; без текста, контактов и сырых счётчиков. */
final class ObserveSupportBehavior implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 5;

    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
        public readonly bool $activity,
        public readonly bool $repetition,
        public readonly bool $guest,
        public readonly int $expiresAt,
        public readonly string $cacheStore,
        public readonly string $lockOwner,
    ) {}

    public function handle(BehaviorObservation $service): void
    {
        $service->process($this);
    }
}
