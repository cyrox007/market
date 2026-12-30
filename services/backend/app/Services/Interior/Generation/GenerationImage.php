<?php

namespace App\Services\Interior\Generation;

use InvalidArgumentException;

/** The caller must provide authorized, fully normalized pixels; no arbitrary URL or raw upload path. */
final class GenerationImage
{
    public readonly string $mime;

    public readonly int $width;

    public readonly int $height;

    public readonly string $sha256;

    public function __construct(#[\SensitiveParameter] private readonly string $bytes)
    {
        if (strlen($bytes) < 1 || strlen($bytes) > 8 * 1024 * 1024) {
            throw new InvalidArgumentException('Invalid reference size.');
        }
        $shape = @getimagesizefromstring($bytes);
        if (! $shape || ! in_array($shape['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || min($shape[0], $shape[1]) < 256 || max($shape[0], $shape[1]) > 4096 || $shape[0] * $shape[1] > 12_000_000
            || max($shape[0], $shape[1]) > 8 * min($shape[0], $shape[1])) {
            throw new InvalidArgumentException('Invalid reference image.');
        }
        $this->mime = $shape['mime'];
        $this->width = $shape[0];
        $this->height = $shape[1];
        $this->sha256 = hash('sha256', $bytes);
    }

    public function dataUrl(): string
    {
        return 'data:'.$this->mime.';base64,'.base64_encode($this->bytes);
    }
}
