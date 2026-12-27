<?php

namespace App\Jobs;

use App\Services\SupportChat\SyntheticExperimentRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class EvaluateSyntheticSupportExperiment implements ShouldQueue
{
    use Queueable;
    public int $tries = 1;
    public int $timeout = 15;
    public function __construct(public readonly int $nonce) {}
    public function handle(SyntheticExperimentRegistry $registry): void { $registry->process($this->nonce); }
}
