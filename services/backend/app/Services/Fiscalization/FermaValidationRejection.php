<?php

namespace App\Services\Fiscalization;

use RuntimeException;

final class FermaValidationRejection extends RuntimeException
{
    public const REASON = 'ferma_validation_rejected';
}
