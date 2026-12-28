<?php

namespace App\Services\Interior;

/** Public capability and explicit scoped consent, independent of transport. */
interface VisualizationProvider
{
    public function availability(): string;

    public function consentVersion(): string;

    public function consentDescription(): string;
}
