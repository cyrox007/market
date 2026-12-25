<?php

namespace App\Services\SupportChat;

use App\Models\SupportBehaviorObservation;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * F02: наблюдение без влияния на существующее решение F01.
 * Не читает тело сообщения, контакты, профиль, IP, fingerprint или секрет сессии.
 */
final class BehaviorObservation
{
    private const VERSION = 1;

    private const RETENTION_DAYS = 7;

    private const MAX_RECENT_STARTS = 6;

    private const LABELS = [
        'message_activity' => 'Повышенная частота сообщений',
        'repetition_activity' => 'Повторы сообщений',
        'conversation_activity' => 'Несколько недавних обращений',
    ];

    /** Только после фиксации обычного обращения. Сбой этой необязательной части не откатывает принятый ответ. */
    public function afterCustomerMessage(int $conversationId, int $messageId, int $recent, int $repeats, bool $guest): void
    {
        if (! config('support_chat.behavior_shadow_enabled', false)) {
            return;
        }
        try {
            DB::afterCommit(function () use ($conversationId, $messageId, $recent, $repeats, $guest): void {
                try {
                    $this->observe($conversationId, $messageId, $recent, $repeats, $guest);
                } catch (\Throwable $failure) {
                    $this->reportFailure($failure);
                }
            });
        } catch (\Throwable $failure) {
            $this->reportFailure($failure);
        }
    }

    private function observe(int $conversationId, int $messageId, int $recent, int $repeats, bool $guest): void
    {
        if (! config('support_chat.behavior_shadow_enabled', false)) {
            return;
        }
        // Отдельная короткая транзакция, без повторов и без сетевых обращений.
        DB::transaction(function () use ($conversationId, $messageId, $recent, $repeats, $guest): void {
            $row = SupportConversation::query()->select(['id', 'owner_id', 'guest_digest', 'last_customer_id', 'purged_at'])
                // MySQL: не ждать заблокированный диалог (SQLite не добавляет lock clause).
                ->lock('for update nowait')->find($conversationId);
            // Запоздалое вычисление не изменяет последний снимок; не склеиваем гостя с новым контекстом покупателя.
            if (! $row || $row->purged_at || $row->last_customer_id !== $messageId
                || ($row->owner_id === null) !== $guest || ($guest && $row->guest_digest === null)) {
                return;
            }

            // Тот же scope, что у чата. Считаем только ограниченный набор недавних начал диалога в SQL.
            // Никаких новых идентификаторов и общего поиска по контактам/другим пользователям.
            $bounded = SupportConversation::query()->customer($row->owner_id, $row->guest_digest)
                ->where('created_at', '>=', now()->subMinutes(20))
                ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_RECENT_STARTS)->select('id');
            $starts = DB::query()->fromSub($bounded->toBase(), 'recent_support_starts')->count();

            // Одинаковая версия правил для гостя и покупателя. Категория нужна только для будущей отдельной проверки качества.
            // Храним не числа и не признаки текста, а наличие обобщённых сигналов.
            $signals = [];
            if ($recent >= 4) {
                $signals[] = 'message_activity';
            }
            if ($repeats >= 1) {
                $signals[] = 'repetition_activity';
            }
            if ($starts >= 3) {
                $signals[] = 'conversation_activity';
            }
            SupportBehaviorObservation::query()->upsert([[
                'conversation_id' => $row->id, 'message_id' => $messageId,
                'source_type' => $guest ? 'guest' : 'buyer',
                'feature_version' => self::VERSION, 'signals' => json_encode($signals, JSON_THROW_ON_ERROR),
                'expires_at' => now()->addDays(self::RETENTION_DAYS),
            ]], ['conversation_id'], ['message_id', 'source_type', 'feature_version', 'signals', 'expires_at', 'created_at', 'updated_at']);
        });
    }

    /**
     * Только модератор с актуальным правом на это обращение. Нет чисел, внутренних порогов и технических ключей.
     * @return array{summary:string,reasons:list<string>}|null
     */
    public function moderatorSummary(SupportConversation $row, User $actor): ?array
    {
        if (! config('support_chat.behavior_shadow_enabled', false)) {
            return null;
        }
        try {
            $current = SupportConversation::query()->select(['id', 'moderation_state', 'purged_at', 'last_customer_id'])->find($row->id);
            $user = $actor->fresh();
            if (! $current || ! $user || $current->purged_at || Gate::forUser($user)->denies('moderate', $current)) {
                return null;
            }
            $observation = SupportBehaviorObservation::query()->where('conversation_id', $current->id)
                ->where('message_id', $current->last_customer_id)->where('feature_version', self::VERSION)
                ->where('expires_at', '>', now())->first();
            if (! $observation || ! is_array($observation->signals)) {
                return null;
            }
            // Повреждённая или неизвестная структура не превращается в заключение «признаков нет».
            if (! array_is_list($observation->signals)) {
                return null;
            }
            foreach ($observation->signals as $signal) {
                if (! is_string($signal) || ! array_key_exists($signal, self::LABELS)) {
                    return null;
                }
            }
            $reasons = [];
            foreach (array_keys(self::LABELS) as $signal) {
                if (in_array($signal, $observation->signals, true)) {
                    $reasons[] = self::LABELS[$signal];
                }
            }

            return [
                'summary' => match (count($reasons)) {
                    0 => 'В наблюдаемых агрегатах признаков нет',
                    1 => 'Отдельный поведенческий признак',
                    default => 'Несколько поведенческих признаков',
                },
                'reasons' => $reasons,
            ];
        } catch (\Throwable $failure) {
            $this->reportFailure($failure);

            return null;
        }
    }

    /** Даже выключенный режим очищает просроченные снимки, ограниченно, без удаления переписки и меток. */
    public function pruneExpired(int $limit = 200): int
    {
        try {
            $now = now();
            $ids = SupportBehaviorObservation::query()->where('expires_at', '<=', $now)
                ->orderBy('expires_at')->orderBy('conversation_id')->limit(max(1, min(500, $limit)))->pluck('conversation_id');
            // При параллельном свежем наблюдении срок проверяется вновь в DELETE.
            return $ids->isEmpty() ? 0 : SupportBehaviorObservation::query()->whereIn('conversation_id', $ids)
                ->where('expires_at', '<=', $now)->delete();
        } catch (\Throwable $failure) {
            $this->reportFailure($failure);

            return 0;
        }
    }

    private function reportFailure(\Throwable $failure): void
    {
        // Ограничиваем сообщения при массовом сбое; не записываем исключение, запрос, параметры, содержимое или контекст клиента.
        try {
            if (Cache::add('support_behavior_shadow_failure_v1', true, 60)) {
                logger()->warning('Поведенческое наблюдение обращений недоступно', ['failure_type' => $failure::class]);
            }
        } catch (\Throwable) {
            // Отказ диагностики также не должен нарушить чат.
        }
    }
}
