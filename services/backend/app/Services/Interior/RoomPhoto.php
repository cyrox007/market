<?php

namespace App\Services\Interior;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Full bounded decode and canonical JPEG encoding; never retain the original or its metadata. */
final class RoomPhoto
{
    private const MAX_BYTES = 8 * 1024 * 1024;

    private const MAX_PIXELS = 12_000_000;

    private const MAX_SIDE = 2048;

    public function normalize(UploadedFile $upload): array
    {
        $size = $upload->getSize();
        $path = $upload->getRealPath();
        if (! $upload->isValid() || ! $path || ! is_int($size) || $size < 1 || $size > self::MAX_BYTES) {
            $this->invalid();
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            $this->invalid();
        }

        return $this->normalizeBytes($bytes);
    }

    /** Reuse one full bounded in-memory decoder; no temporary room/result files outside managed storage. */
    public function normalizeBytes(#[\SensitiveParameter] string $bytes): array
    {
        if (strlen($bytes) < 1 || strlen($bytes) > self::MAX_BYTES) {
            $this->invalid();
        }
        $header = @getimagesizefromstring($bytes);
        if (! $header || ! in_array($header['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || min($header[0], $header[1]) < 256 || max($header[0], $header[1]) > 8192 || $header[0] * $header[1] > self::MAX_PIXELS) {
            $this->invalid();
        }
        abort_unless(extension_loaded('gd') && ($header['mime'] !== 'image/jpeg' || extension_loaded('exif')), 503, 'Подготовка фото недоступна.');
        $memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($memoryLimit > 0 && memory_get_usage(true) + $header[0] * $header[1] * 12 + 40 * 1024 * 1024 > $memoryLimit) {
            $this->invalid();
        }
        // GD may recover a partial corrupt image with warnings. Reject that, too.
        $decodeWarning = false;
        set_error_handler(static function () use (&$decodeWarning): bool {
            $decodeWarning = true;

            return true;
        });
        try {
            $image = imagecreatefromstring($bytes);
        } catch (\Throwable) {
            $image = false;
        } finally {
            restore_error_handler();
        }
        if (! $image || $decodeWarning) {
            $this->invalid();
        }
        // Orient all eight EXIF cases before stripping metadata. Missing EXIF is ordinary.
        $orientation = 1;
        if ($header['mime'] === 'image/jpeg') {
            $stream = fopen('php://memory', 'w+b');
            if (! $stream) {
                $this->invalid();
            }
            try {
                if (fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
                    $this->invalid();
                }
                $orientation = (int) (@exif_read_data($stream)['Orientation'] ?? 1);
            } finally {
                fclose($stream);
            }
        }
        unset($bytes);
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3 => 180, 5,8 => 90, 6,7 => -90, default => 0
        };
        if ($angle) {
            $rotated = imagerotate($image, $angle, 0);
            if (! $rotated) {
                $this->invalid();
            }
            $image = $rotated;
        }
        $ratio = min(1, self::MAX_SIDE / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $ratio));
        $height = max(1, (int) round(imagesy($image) * $ratio));
        if (min($width, $height) < 256) {
            $this->invalid();
        }
        $normalized = imagecreatetruecolor($width, $height);
        if (! $normalized) {
            $this->invalid();
        }
        imagefill($normalized, 0, 0, imagecolorallocate($normalized, 255, 255, 255));
        if (! imagecopyresampled($normalized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image))) {
            $this->invalid();
        }
        unset($image);
        ob_start();
        try {
            $encoded = imagejpeg($normalized, null, 90);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $encoded || ! is_string($jpeg) || $jpeg === '' || strlen($jpeg) > self::MAX_BYTES) {
            $this->invalid();
        }

        return ['bytes' => $jpeg, 'sha256' => hash('sha256', $jpeg), 'width' => $width, 'height' => $height];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['photo' => 'Фото должно быть читаемым JPEG, PNG или WebP, 256 px по каждой стороне, до 12 Мп, 8192 px и 8 МиБ.']);
    }
}
