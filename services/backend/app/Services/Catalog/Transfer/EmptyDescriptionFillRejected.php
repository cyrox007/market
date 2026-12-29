<?php

declare(strict_types=1);

namespace App\Services\Catalog\Transfer;

/** Fixed, operator-facing message; never includes external response data. */
final class EmptyDescriptionFillRejected extends \RuntimeException {}
