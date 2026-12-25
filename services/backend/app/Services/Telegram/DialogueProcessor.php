<?php
namespace App\Services\Telegram;

use App\Models\TelegramCallback;
use App\Models\TelegramDialogue;
use App\Models\TelegramReply;
use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\DB;

/** The entire state transition and outgoing intents are committed before acknowledging delivery. */
final class DialogueProcessor
{
    public function receive(BotProfile $bot, IncomingUpdate $update): void
    {
        DB::transaction(function () use ($bot, $update): void {
            $inserted = TelegramUpdate::query()->insertOrIgnore([
                'bot_id' => $bot->botId, 'update_id' => $update->id, 'received_at' => now(),
            ]);
            if (! $inserted) { return; }
            $record = TelegramUpdate::query()->where('bot_id', $bot->botId)->where('update_id', $update->id)->firstOrFail();
            TelegramDialogue::query()->insertOrIgnore([
                'bot_id' => $bot->botId, 'profile' => $bot->name, 'chat_id' => $update->chatId,
                'revision' => 0, 'last_update_id' => 0, 'stage' => 'idle', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $dialogue = TelegramDialogue::query()->where('bot_id', $bot->botId)->where('chat_id', $update->chatId)->lockForUpdate()->firstOrFail();
            if ($dialogue->profile !== $bot->name) { return; }
            // Telegram may choose a new random update id after a week without updates.
            $stale = $dialogue->revision > 0 && $dialogue->updated_at->gt(now()->subDays(7)) && $update->id <= $dialogue->last_update_id;
            if ($update->callbackId !== null) {
                $this->callback($record, $dialogue, $update, $stale);
                return;
            }
            if ($stale || $update->command === null) { return; }
            $dialogue->last_update_id = $update->id;
            $dialogue->revision++;
            $dialogue->stage = $update->command === '/cancel' ? 'idle' : 'ready';
            $dialogue->save();
            $text = match ($update->command) {
                '/cancel' => 'Диалог завершён. Начать снова: /start.',
                '/help' => 'Команды: /start, /resume, /cancel. Каталог пока недоступен.',
                default => 'Диалог с магазином готов. Каталог пока недоступен.',
            };
            $parameters = ['text' => $text];
            if ($dialogue->stage === 'ready') {
                $token = bin2hex(random_bytes(16));
                TelegramCallback::query()->create([
                    'dialogue_id' => $dialogue->id, 'digest' => hash('sha256', $token),
                    'revision' => $dialogue->revision, 'action' => 'resume', 'expires_at' => now()->addMinutes(15),
                ]);
                $parameters['keyboard'] = ['inline_keyboard' => [[['text' => 'Продолжить', 'callback_data' => $token]]]];
            }
            $this->reply($record, $dialogue, 'send', $parameters);
        }, 3);
    }

    private function callback(TelegramUpdate $record, TelegramDialogue $dialogue, IncomingUpdate $update, bool $stale): void
    {
        $callback = (! $stale && $update->callbackData !== null && $update->messageId !== null)
            ? TelegramCallback::query()->where('dialogue_id', $dialogue->id)
                ->where('digest', hash('sha256', $update->callbackData))->where('revision', $dialogue->revision)
                ->where('message_id', $update->messageId)
                ->where('expires_at', '>', now())->where('action', 'resume')->first()
            : null;
        if ($callback && $dialogue->stage === 'ready') {
            $callback->delete();
            $dialogue->revision++;
            $dialogue->last_update_id = $update->id;
            $dialogue->save();
            $this->reply($record, $dialogue, 'ack', ['callback_id' => $update->callbackId, 'text' => 'Диалог восстановлен.']);
            $this->reply($record, $dialogue, 'edit', ['message_id' => $update->messageId, 'text' => 'Диалог восстановлен. Каталог пока недоступен.', 'keyboard' => ['inline_keyboard' => []]]);
        } else {
            $this->reply($record, $dialogue, 'ack', ['callback_id' => $update->callbackId, 'text' => 'Кнопка устарела. Используйте /resume.']);
        }
    }

    private function reply(TelegramUpdate $record, TelegramDialogue $dialogue, string $method, array $parameters): void
    {
        $reply = TelegramReply::query()->create([
            'dialogue_id' => $dialogue->id, 'update_record_id' => $record->id, 'revision' => $dialogue->revision,
            'method' => $method, 'parameters' => $parameters, 'state' => 'pending', 'available_at' => now(),
            'expires_at' => now()->addSeconds($method === 'ack' ? 45 : 900),
        ]);
        DB::afterCommit(fn () => app(ReplyDelivery::class)->dispatch((int) $reply->id));
    }
}
