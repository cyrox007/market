<?php

namespace App\Services\Telegram;

use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

/** Изолированные реквизиты одного бота; никогда не сериализовать в очередь. */
final readonly class BotProfile
{
    private function __construct(
        public string $name,
        public int $botId,
        #[SensitiveParameter] private string $token,
        #[SensitiveParameter] private string $secret,
    ) {}

    public static function fromConfig(string $name): self
    {
        if (! in_array($name, ['test', 'production'], true)) {
            throw new InvalidArgumentException('Unknown Telegram bot profile.');
        }
        if (config('telegram.enabled') !== true) {
            throw new LogicException('Telegram integration is disabled.');
        }
        if (($name === 'production' && ! app()->environment('production'))
            || ($name === 'test' && ! app()->environment(['local', 'testing', 'staging']))) {
            throw new LogicException('Telegram bot profile does not match the application environment.');
        }
        $selected = self::configured($name);
        $otherName = $name === 'test' ? 'production' : 'test';
        $other = config('telegram.bots.'.$otherName, []);
        if (! is_array($other)) {
            throw new LogicException('Invalid Telegram bot profile configuration.');
        }
        // Пустой второй профиль допустим на изолированном стенде; частичный — нет.
        if (array_filter($other, fn ($value) => $value !== null && $value !== '') !== []) {
            $other = self::configured($otherName);
            if ($selected->botId === $other->botId
                || hash_equals($selected->token, $other->token)
                || hash_equals($selected->secret, $other->secret)) {
                throw new LogicException('Telegram bot profiles must use distinct identities and secrets.');
            }
        }

        return $selected;
    }

    private static function configured(string $name): self
    {
        $settings = config('telegram.bots.'.$name);
        if (! is_array($settings)) {
            throw new LogicException('Invalid Telegram bot profile configuration.');
        }
        $id = $settings['id'] ?? null;
        $token = $settings['token'] ?? null;
        $secret = $settings['secret'] ?? null;
        if ((! is_int($id) && ! is_string($id))
            || ! preg_match('/^[1-9][0-9]{0,15}$/D', (string) $id)
            || ! is_string($token) || ! preg_match('/^[1-9][0-9]{0,15}:[A-Za-z0-9_-]{20,128}$/D', $token)
            || ! str_starts_with($token, (string) $id.':')
            || ! is_string($secret) || ! preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)) {
            throw new LogicException('Invalid Telegram bot profile configuration.');
        }

        return new self($name, (int) $id, $token, $secret);
    }

    public function token(): string
    {
        return $this->token;
    }

    public function webhookSecret(): string
    {
        return $this->secret;
    }

    public function matches(self $other): bool
    {
        return $this->name === $other->name && $this->botId === $other->botId
            && hash_equals($this->token, $other->token) && hash_equals($this->secret, $other->secret);
    }

    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'botId' => $this->botId];
    }

    public function __serialize(): array
    {
        throw new LogicException('Telegram bot credentials must not be serialized.');
    }
}
