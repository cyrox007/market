<?php
namespace App\Services\Telegram;

/** Current operator-confirmed published reference, not a second legal CMS. No default version is invented. */
final class TelegramLegalTerms
{
    public function current(): ?array
    {
        if (config('telegram.checkout_enabled') !== true) { return null; }
        $version = config('telegram.legal_version');
        $base = rtrim((string) config('app.frontend_url'), '/');
        $parts = parse_url($base);
        if (! is_string($version) || ! preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $version)
            || ! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || ! filter_var($base, FILTER_VALIDATE_URL) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || ! empty($parts['path'])) {
            return null;
        }
        return ['version' => $version, 'offer_url' => $base.'/oferta', 'privacy_url' => $base.'/privacy'];
    }
}
