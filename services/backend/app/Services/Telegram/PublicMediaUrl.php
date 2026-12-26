<?php

namespace App\Services\Telegram;

/** Only URLs from the explicitly approved public Media disk; no fetch/probe. */
final class PublicMediaUrl
{
    public static function accepts(string $url): bool
    {
        $origin = config('telegram.public_media_origin');
        $storage = config('filesystems.disks.public.url');
        if (! is_string($origin) || ! is_string($storage) || config('filesystems.disks.public.visibility') !== 'public') {
            return false;
        }
        $allowed = self::parts($origin);
        $base = self::parts($storage);
        $candidate = self::parts($url);
        if (! $allowed || ! $base || ! $candidate || ! in_array($allowed['path'] ?? '', ['', '/'], true)
            || self::origin($allowed) !== self::origin($base) || self::origin($allowed) !== self::origin($candidate)) {
            return false;
        }
        $prefix = rtrim(rawurldecode($base['path'] ?? ''), '/');
        $path = rawurldecode($candidate['path'] ?? '');

        return $prefix !== '' && str_starts_with($path, $prefix.'/') && strlen($path) > strlen($prefix) + 1;
    }

    private static function parts(string $url): ?array
    {
        if (strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        $path = rawurldecode($parts['path'] ?? '');
        if (preg_match('/[\\x00-\\x1f\\x7f%\\\\\\\\]/', $path) || preg_match('~(?:^|/)\\.{1,2}(?:/|$)~', $path)
            || preg_match('~%(?:2f|5c)~i', $parts['path'] ?? '')) {
            return null;
        }

        return $parts;
    }

    private static function origin(array $parts): array
    {
        return [strtolower($parts['host']), $parts['port'] ?? 443];
    }
}
