<?php

namespace App\Services\Interior;

final class UnconfiguredVisualizationProvider implements VisualizationProvider
{
    public function availability(): string
    {
        return config('interior_visualization.enabled') === true ? 'unconfigured' : 'disabled';
    }
}
