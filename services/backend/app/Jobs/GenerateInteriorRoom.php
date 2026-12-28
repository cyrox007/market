<?php

namespace App\Jobs;

use App\Services\Interior\Generation\RoomGeneration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class GenerateInteriorRoom implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public function __construct(public readonly string $preparationId, public readonly string $token)
    {
        $this->onQueue('default');
    }

    public function handle(RoomGeneration $generation): void
    {
        $generation->run($this->preparationId, $this->token);
    }
}
