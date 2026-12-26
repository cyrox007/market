<?php
namespace App\Services\Telegram;

use InvalidArgumentException;

/** Only known commands and private-chat callback metadata cross the parser boundary. */
final readonly class IncomingUpdate
{
    public function __construct(
        public int $id,
        public int $chatId,
        public ?string $command,
        public ?string $callbackId,
        public ?string $callbackData,
        public ?int $messageId,
        public ?string $query = null,
        public bool $photoMessage = false,
    ) {}

    public static function parse(array $raw): ?self
    {
        $id = $raw['update_id'] ?? null;
        if (! self::validId($id, true)) {
            throw new InvalidArgumentException('invalid_update');
        }
        if (isset($raw['message'], $raw['callback_query'])) {
            throw new InvalidArgumentException('invalid_update');
        }
        if (is_array($message = $raw['message'] ?? null)) {
            if (! self::privateSender($message['chat'] ?? null, $message['from'] ?? null)) {
                return null;
            }
            $text = $message['text'] ?? null;
            $command = is_string($text) && in_array($text, ['/start', '/help', '/cancel', '/resume', '/catalog', '/search', '/region', '/cart'], true) ? $text : null;
            $query = $command === null && is_string($text) ? trim($text) : null;
            if ($query !== null && (mb_strlen($query) < 2 || mb_strlen($query) > 80 || str_contains($query, '%') || ! preg_match('/[\p{L}\p{N}]/u', $query) || count(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: []) > 8 || preg_match('/[\p{Cc}\p{Cf}]/u', $query) || str_starts_with($query, '/'))) { $query = null; }
            return $command === null && $query === null ? null : new self($id, $message['chat']['id'], $command, null, null, null, $query);
        }
        if (is_array($callback = $raw['callback_query'] ?? null)) {
            $message = $callback['message'] ?? null;
            if (! is_array($message) || ! self::privateSender($message['chat'] ?? null, $callback['from'] ?? null)) {
                return null;
            }
            $callbackId = $callback['id'] ?? null;
            if (! is_string($callbackId) || ! preg_match('/^[\x21-\x7e]{1,256}$/D', $callbackId)) {
                throw new InvalidArgumentException('invalid_callback');
            }
            $data = $callback['data'] ?? null;
            $messageId = $message['message_id'] ?? null;
            // Old or unsupported callbacks are acknowledged without applying their action.
            return new self($id, $message['chat']['id'], null, $callbackId,
                is_string($data) && strlen($data) <= 64 ? $data : null,
                self::validId($messageId) ? $messageId : null, null, is_array($message['photo'] ?? null));
        }
        return null;
    }

    private static function validId(mixed $value, bool $zero = false): bool
    {
        return is_int($value) && $value >= ($zero ? 0 : 1) && $value <= 4503599627370495;
    }

    private static function privateSender(mixed $chat, mixed $from): bool
    {
        return is_array($chat) && is_array($from) && ($chat['type'] ?? null) === 'private'
            && self::validId($chat['id'] ?? null) && ($chat['id'] === ($from['id'] ?? null))
            && ($from['is_bot'] ?? true) === false;
    }
}
