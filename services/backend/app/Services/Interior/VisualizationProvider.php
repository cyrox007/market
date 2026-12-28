<?php

namespace App\Services\Interior;

/** No submission/generation contract or implementation until a provider is separately approved. */
interface VisualizationProvider
{
    public function availability(): string;
}
