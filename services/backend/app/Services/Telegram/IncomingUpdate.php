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
            $command = is_string($text) && in_array($text, ['/start', '/help', '/cancel', '/resume'], true) ? $text : null;
            return $command === null ? null : new self($id, $message['chat']['id'], $command, null, null, null);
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
                self::validId($messageId) ? $messageId : null);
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
