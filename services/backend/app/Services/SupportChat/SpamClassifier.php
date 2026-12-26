<?php

namespace App\Services\SupportChat;

use App\Models\SupportClassifierState;
use App\Models\SupportConversation;
use App\Models\SupportModerationAction;
use App\Models\SupportTrainingSample;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Небольшой локальный Bernoulli Naive Bayes: только хеш-бакеты и счётчики классов. */
final class SpamClassifier
{
    public function __construct(private ModerationRouting $routing) {}

    private const WIDTH = 128;
    private const MIN_CLASS = 20;

    /** @return array{score:int,reasons:list<string>,features:list<int>,trained:bool} */
    public function evaluate(string $body, int $recent, int $repeats): array
    {
        $reasons = [];
        $score = 0;
        $links = preg_match_all('~https?://|www\.~iu', $body);
        if ($recent >= 8) { $score += 35; $reasons[] = 'frequent_messages'; }
        if ($repeats >= 2) { $score += 35; $reasons[] = 'repeated_messages'; }
        if ($links >= 3) { $score += 25; $reasons[] = 'many_links'; }
        if ($links && preg_match('~(?:заработ[а-я]*|реклам[а-я]*|продвижени[а-я]*|розыгрыш)~iu', $body)) { $score += 20; $reasons[] = 'unsolicited_promotion'; }
        if (preg_match('~(?:код из смс|пароль от банка|переведите деньги на карту|пин-код)~iu', $body)) {
            $reasons[] = 'fraud_warning'; // Не доказательство; не меняет заказ/оплату/аккаунт.
            $score += 20;
        }
        $features = $this->features($body, $reasons);
        try {
            $stats = SupportClassifierState::find(1)?->statistics ?? $this->emptyStatistics();
            if (! is_int($stats['spam']['total'] ?? null) || ! is_int($stats['ham']['total'] ?? null)
                || $stats['spam']['total'] < 0 || $stats['ham']['total'] < 0
                || ! is_array($stats['spam']['buckets'] ?? null) || ! is_array($stats['ham']['buckets'] ?? null)) {
                throw new \UnexpectedValueException('Invalid classifier state');
            }
            $trained = min($stats['spam']['total'], $stats['ham']['total']) >= self::MIN_CLASS;
            if ($trained && $features) {
                $logOdds = log(($stats['spam']['total'] + 1) / ($stats['ham']['total'] + 1));
                // Сглаживание Лапласа; ограничиваем влияние небольшого числа признаков.
                foreach ($features as $bucket) {
                    $p = ($stats['spam']['buckets'][$bucket] ?? 0) + 1;
                    $q = ($stats['ham']['buckets'][$bucket] ?? 0) + 1;
                    $logOdds += max(-1.5, min(1.5, log(($p / ($stats['spam']['total'] + 2)) / ($q / ($stats['ham']['total'] + 2)))));
                }
                $probability = 1 / (1 + exp(-max(-20, min(20, $logOdds))));
                // Один статистический сигнал сам по себе никогда не блокирует обычный текст.
                if ($probability >= .9 && $score >= 20) { $score += 20; $reasons[] = 'learned_risk'; }
            }
        } catch (\Throwable $failure) {
            // Сбой статистической части не останавливает детерминированную проверку и прием сообщения.
            logger()->warning('Статистическая проверка обращения недоступна',['failure_type'=>$failure::class]);
            return ['score'=>$score,'reasons'=>[...$reasons,'classifier_unavailable'],'features'=>$features,'trained'=>false];
        }
        return ['score' => min(100, $score), 'reasons' => $reasons, 'features' => $features, 'trained' => $trained];
    }

    /** @return list<int> Не сохраняем слова, URL, цифры, электронные адреса или исходный текст. */
    public function features(string $body, array $signals): array
    {
        $body = preg_replace('~https?://\S+|www\.\S+|\S+@\S+|\d+~iu', ' ', mb_strtolower($body));
        preg_match_all('/\p{L}{3,24}/u', $body ?? '', $matches);
        $tokens = array_slice(array_values(array_unique($matches[0] ?? [])), 0, 40);
        $buckets = [];
        foreach ($tokens as $token) {
            $digest = hash_hmac('sha256', 'support-word:'.$token, (string) config('app.key'));
            $buckets[] = hexdec(substr($digest, 0, 2)) % self::WIDTH;
        }
        foreach (array_values(array_unique($signals)) as $signal) {
            $digest = hash_hmac('sha256', 'support-signal:'.$signal, (string) config('app.key'));
            $buckets[] = self::WIDTH + (hexdec(substr($digest, 0, 2)) % 16);
        }
        $buckets = array_values(array_unique($buckets)); sort($buckets);
        return $buckets;
    }

    private function emptyStatistics(): array
    {
        return ['spam' => ['total' => 0, 'buckets' => []], 'ham' => ['total' => 0, 'buckets' => []]];
    }

    /** Разметка и корректировка модели — одна транзакция, до любого удаления. */
    public function label(int $id, User $actor, bool $spam): SupportConversation
    {
        return DB::transaction(function () use ($id, $actor, $spam): SupportConversation {
            $conversation = SupportConversation::query()->lockForUpdate()->findOrFail($id);
            Gate::forUser($actor->fresh())->authorize('moderate', $conversation);
            $sample = $conversation->trainingSample()->first();
            if ($sample && $sample->spam === $spam) {
                $this->routing->applyLabel($conversation,$actor,$spam,(int)$sample->version,false,$sample->trained_at);
                return $conversation;
            }
            if ($sample && $conversation->purged_at) { $features = $sample->features; }
            else {
                $vectors = $conversation->messages()->where('author', 'customer')->latest('id')->limit(20)->get(['features'])->flatMap(fn ($message) => $message->features ?? []);
                $features = $vectors->unique()->sort()->values()->all();
            }
            SupportClassifierState::query()->insertOrIgnore(['id' => 1, 'statistics' => json_encode($this->emptyStatistics(), JSON_THROW_ON_ERROR), 'version' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $model = SupportClassifierState::query()->lockForUpdate()->findOrFail(1);
            $statistics = $model->statistics;
            if ($sample) { $this->adjust($statistics, $sample->spam, $sample->features, -1); }
            $this->adjust($statistics, $spam, $features, 1);
            $model->update(['statistics' => $statistics, 'version' => $model->version + 1]);
            $version = ($sample?->version ?? 0) + 1;
            $trainedAt = now();
            SupportTrainingSample::query()->updateOrCreate(['conversation_id' => $id], ['spam' => $spam, 'features' => $features, 'version' => $version, 'trained_at' => $trainedAt]);
            $this->routing->applyLabel($conversation,$actor,$spam,$version,true,$trainedAt);
            return $conversation;
        });
    }

    private function adjust(array &$statistics, bool $spam, array $features, int $direction): void
    {
        $class = $spam ? 'spam' : 'ham';
        $statistics[$class]['total'] = max(0, $statistics[$class]['total'] + $direction);
        foreach ($features as $bucket) {
            $statistics[$class]['buckets'][$bucket] = max(0, ($statistics[$class]['buckets'][$bucket] ?? 0) + $direction);
        }
    }

    public function purge(int $limit = 100): int
    {
        $cutoff = now()->subDays(max(1, (int) config('support_chat.quarantine_days', 7)));
        $ids = SupportConversation::where('moderation_state',SupportConversation::MODERATION_QUARANTINE)->whereNull('purged_at')->where('spam_at', '<=', $cutoff)
            ->orderBy('id')->limit(min(500, max(1, $limit)))->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id, $cutoff): int {
                $conversation = SupportConversation::query()->lockForUpdate()->findOrFail($id);
                $sample = $conversation->trainingSample()->first();
                if ($conversation->moderation_state !== SupportConversation::MODERATION_QUARANTINE || $conversation->purged_at || ! $conversation->spam_at || $conversation->spam_at->gt($cutoff)
                    || ! $sample?->spam || ! $sample->trained_at || $sample->trained_at->lt($conversation->spam_at)) { return 0; }
                app(TrainingDataset::class)->forget((int) $id);
                $conversation->messages()->delete();
                \App\Models\CustomerNotificationEvent::where('support_conversation_id', $id)->delete();
                $conversation->update(['creation_key' => bin2hex(random_bytes(32)), 'purged_at' => now(), 'owner_id' => null, 'guest_digest' => null, 'guest_contact' => null, 'assigned_to' => null,
                    'customer_read_id' => 0, 'manager_read_id' => 0, 'last_customer_id' => 0, 'last_manager_id' => 0]);
                SupportModerationAction::create(['conversation_id' => $id, 'action' => 'purge', 'label_version' => $sample->version]);
                return 1;
            });
        }
        return $count;
    }
}
