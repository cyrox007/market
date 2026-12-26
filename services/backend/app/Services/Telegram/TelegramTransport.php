<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/** Один ограниченный запрос Bot API; повтор и дедупликация принадлежат outbox. */
final class TelegramTransport
{
    private const API = 'https://api.telegram.org/bot';

    public function sendMessage(BotProfile $bot, int $chatId, #[SensitiveParameter] string $text, #[SensitiveParameter] ?array $keyboard = null): TransportResult
    {
        return $this->request($bot, 'sendMessage', $this->messagePayload($chatId, $text, $keyboard), true);
    }

    public function sendPhoto(BotProfile $bot, int $chatId, string $publicUrl, #[SensitiveParameter] string $caption, #[SensitiveParameter] ?array $keyboard = null): TransportResult
    {
        if (! PublicMediaUrl::accepts($publicUrl) || ! mb_check_encoding($caption, 'UTF-8') || mb_strlen($caption, 'UTF-8') > 1024) {
            throw new InvalidArgumentException('Invalid Telegram photo parameters.');
        }
        $payload = $this->messagePayload($chatId, $caption, $keyboard);
        unset($payload['text'], $payload['link_preview_options']);
        $payload['photo'] = $publicUrl;
        $payload['caption'] = $caption;

        return $this->request($bot, 'sendPhoto', $payload, true);
    }

    public function editMessageText(BotProfile $bot, int $chatId, int $messageId, #[SensitiveParameter] string $text, #[SensitiveParameter] ?array $keyboard = null): TransportResult
    {
        if ($messageId <= 0 || ($keyboard !== null && ! array_key_exists('inline_keyboard', $keyboard))) {
            throw new InvalidArgumentException('Invalid Telegram edit message parameters.');
        }

        return $this->request($bot, 'editMessageText', $this->messagePayload($chatId, $text, $keyboard) + ['message_id' => $messageId], true);
    }

    public function answerCallbackQuery(BotProfile $bot, #[SensitiveParameter] string $callbackId, #[SensitiveParameter] ?string $text = null): TransportResult
    {
        if (! preg_match('/^[\x21-\x7e]{1,256}$/D', $callbackId)
            || ($text !== null && (! mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > 200))) {
            throw new InvalidArgumentException('Invalid Telegram callback response parameters.');
        }
        $payload = ['callback_query_id' => $callbackId];
        if ($text !== null) {
            $payload['text'] = $text;
        }

        return $this->request($bot, 'answerCallbackQuery', $payload, false);
    }

    /** Команды личного диалога в формате BotCommand, без начального `/`. */
    public function commands(): array
    {
        return [
            ['command' => 'start', 'description' => 'Открыть меню'],
            ['command' => 'resume', 'description' => 'Продолжить разговор'],
            ['command' => 'help', 'description' => 'Помощь'],
            ['command' => 'cancel', 'description' => 'Отменить текущий шаг'],
            ['command' => 'catalog', 'description' => 'Каталог товаров'],
            ['command' => 'search', 'description' => 'Поиск по названию или артикулу'],
            ['command' => 'region', 'description' => 'Выбрать регион'],
            ['command' => 'cart', 'description' => 'Моя корзина'],
            ['command' => 'checkout', 'description' => 'Оформить заказ'],
            ['command' => 'orders', 'description' => 'Мои заказы'],
            ['command' => 'notifications', 'description' => 'Уведомления Telegram'],
        ];
    }

    /** Чистый payload setMyCommands, не регистрирует команды. */
    public function commandSettings(): array
    {
        return ['commands' => $this->commands(), 'scope' => ['type' => 'all_private_chats']];
    }

    /** Чистое формирование параметров для отдельно согласованного подключения. */
    public function webhookSettings(BotProfile $bot, string $url, array $allowedUpdates = ['message', 'callback_query']): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
            || ! filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || isset($parts['query'])
            || ! array_is_list($allowedUpdates) || $allowedUpdates === []
            || count($allowedUpdates) !== count(array_unique($allowedUpdates, SORT_REGULAR))) {
            throw new InvalidArgumentException('Invalid Telegram webhook settings.');
        }
        foreach ($allowedUpdates as $update) {
            if (! in_array($update, ['message', 'callback_query'], true)) {
                throw new InvalidArgumentException('Invalid Telegram webhook update type.');
            }
        }
        // Параметры содержат секрет: не сохранять в БД/логе и не отдавать публично.
        return [
            'url' => $url,
            'secret_token' => $bot->webhookSecret(),
            'allowed_updates' => $allowedUpdates,
            'drop_pending_updates' => false,
            'max_connections' => 10,
        ];
    }

    private function messagePayload(int $chatId, #[SensitiveParameter] string $text, #[SensitiveParameter] ?array $keyboard): array
    {
        // MVP — личные чаты, без HTML/Markdown и произвольных получателей по username.
        if ($chatId <= 0 || ! mb_check_encoding($text, 'UTF-8') || trim($text) === '' || mb_strlen($text, 'UTF-8') > 4096) {
            throw new InvalidArgumentException('Invalid Telegram message parameters.');
        }
        $payload = ['chat_id' => $chatId, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];
        if ($keyboard !== null) {
            $this->validateKeyboard($keyboard);
            $payload['reply_markup'] = $keyboard;
        }

        return $payload;
    }

    private function validateKeyboard(#[SensitiveParameter] array $keyboard): void
    {
        $inline = array_key_exists('inline_keyboard', $keyboard);
        $key = $inline ? 'inline_keyboard' : 'keyboard';
        $allowed = $inline ? [$key] : [$key, 'resize_keyboard', 'one_time_keyboard'];
        if (array_diff(array_keys($keyboard), $allowed) !== [] || ! isset($keyboard[$key])
            || ! is_array($keyboard[$key]) || ! array_is_list($keyboard[$key]) || count($keyboard[$key]) > 10) {
            throw new InvalidArgumentException('Invalid Telegram keyboard.');
        }
        foreach (array_diff_key($keyboard, [$key => true]) as $option) {
            if (! is_bool($option)) {
                throw new InvalidArgumentException('Invalid Telegram keyboard.');
            }
        }
        foreach ($keyboard[$key] as $row) {
            if (! is_array($row) || ! array_is_list($row) || count($row) < 1 || count($row) > 8) {
                throw new InvalidArgumentException('Invalid Telegram keyboard row.');
            }
            foreach ($row as $button) {
                if (! is_array($button) || ! is_string($button['text'] ?? null)
                    || ! mb_check_encoding($button['text'], 'UTF-8') || trim($button['text']) === '' || mb_strlen($button['text'], 'UTF-8') > 100) {
                    throw new InvalidArgumentException('Invalid Telegram keyboard button.');
                }
                if ($inline) {
                    if (array_diff(array_keys($button), ['text', 'callback_data']) !== []
                        || ! is_string($button['callback_data'] ?? null) || strlen($button['callback_data']) < 1
                        || strlen($button['callback_data']) > 64 || ! mb_check_encoding($button['callback_data'], 'UTF-8')) {
                        throw new InvalidArgumentException('Invalid Telegram callback button.');
                    }
                } elseif (array_diff(array_keys($button), ['text', 'request_contact']) !== []
                    || (array_key_exists('request_contact', $button) && $button['request_contact'] !== true)) {
                    throw new InvalidArgumentException('Invalid Telegram contact button.');
                }
            }
        }
    }

    private function request(BotProfile $bot, string $method, #[SensitiveParameter] array $payload, bool $expectMessage): TransportResult
    {
        // Проверяем флаг и актуальность профиля повторно: старый объект не может отправлять после выключения/ротации.
        try {
            if (! $bot->matches(BotProfile::fromConfig($bot->name))) {
                return TransportResult::rejected('profile_unavailable');
            }
        } catch (LogicException) {
            return TransportResult::rejected('profile_unavailable');
        }
        try {
            $response = Http::asJson()->acceptJson()->connectTimeout(2)->timeout(5)
                ->withOptions(['verify' => true, 'allow_redirects' => false, 'debug' => false])
                ->post(self::API.$bot->token().'/'.$method, $payload);
        } catch (ConnectionException|RequestException) {
            // Таймаут может случиться после выполнения запроса. Не повторять вслепую.
            return TransportResult::ambiguous('connection_failure');
        }
        $status = $response->status();
        $data = $response->json();
        if (! is_array($data)) {
            return TransportResult::ambiguous('invalid_response');
        }
        if ($response->successful() && ($data['ok'] ?? null) === true) {
            $result = $data['result'] ?? null;
            if ($expectMessage && is_array($result) && is_int($result['message_id'] ?? null) && $result['message_id'] > 0) {
                return TransportResult::sent($result['message_id']);
            }
            if (! $expectMessage && $result === true) {
                return TransportResult::sent();
            }

            return TransportResult::ambiguous('invalid_response');
        }
        if ($status === 429 && ($data['ok'] ?? null) === false && ($data['error_code'] ?? null) === 429) {
            $delay = $data['parameters']['retry_after'] ?? null;
            if (is_int($delay) && $delay > 0 && $delay <= 86400) {
                return TransportResult::rateLimited($delay);
            }

            return TransportResult::ambiguous('invalid_retry_after');
        }
        if ($status >= 400 && $status < 500 && $status !== 429
            && ($data['ok'] ?? null) === false && ($data['error_code'] ?? null) === $status) {
            return TransportResult::rejected(match ($status) {
                401 => 'unauthorized',
                403 => 'forbidden',
                400 => 'bad_request',
                default => 'request_rejected',
            });
        }

        return TransportResult::ambiguous('unknown_outcome');
    }
}
