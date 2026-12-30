<?php

namespace App\Jobs;

use App\Services\Interior\RoomPreparations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class PrepareInteriorRoom implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 30;

    public int $backoff = 30;

    public function __construct(public readonly string $preparationId)
    {
        $this->onQueue('default');
    }

    public function handle(RoomPreparations $preparations): void
    {
        $preparations->prepare($this->preparationId);
    }
}
