<?php

namespace App\Services\Telegram;

/** Не хранит оригинальный JSON Telegram, текст отправки или реквизиты запроса. */
final readonly class TransportResult
{
    private function __construct(
        public string $status,
        public ?int $messageId,
        public ?int $retryAfter,
        public string $reason,
    ) {}

    public static function sent(?int $messageId = null): self
    {
        return new self('sent', $messageId, null, 'ok');
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('retry', null, $retryAfter, 'rate_limited');
    }

    public static function rejected(string $reason): self
    {
        return new self('rejected', null, null, $reason);
    }

    public static function ambiguous(string $reason): self
    {
        return new self('ambiguous', null, null, $reason);
    }
}
