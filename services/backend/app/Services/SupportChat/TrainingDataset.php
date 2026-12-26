<?php

namespace App\Services\SupportChat;

use App\Models\SupportBehaviorObservation;
use App\Models\SupportClassifierState;
use App\Models\SupportConversation;
use App\Models\SupportDatasetSample;
use App\Models\SupportModerationAction;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** F03 only: curated labels, no fitting, routing, public output or contact/text access. */
final class TrainingDataset
{
    public const PURPOSES = [
        'product' => 'Товар', 'order' => 'Заказ', 'delivery' => 'Доставка',
        'return' => 'Возврат', 'other' => 'Другое', 'uncertain' => 'Не определено',
    ];
    public const SAFETY = [
        'ordinary' => 'Обычное', 'spam' => 'Спам', 'flood' => 'Флуд',
        'suspected_fraud' => 'Подозрение на мошенничество', 'uncertain' => 'Не определено',
    ];
    public const REASONS = [
        'reviewed_context' => 'Ручная проверка контекста',
        'insufficient_context' => 'Недостаточно данных',
    ];
    private const SIGNALS = ['message_activity', 'repetition_activity', 'conversation_activity'];
    private const VERSION = 1;
    private const POLICY_ID = 2; // The existing online classifier uses only id=1.
    private const RETENTION_DAYS = 30;
    private const REPORT_LIMIT = 1000;
    private const MAX_REVISIONS = 100;

    public function enabled(): bool
    {
        return (bool) config('support_chat.dataset_labeling_enabled', false);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['dataset' => $message]);
    }

    private function expires(SupportConversation $row): Carbon
    {
        // Absolute lifetime from the group start; editing and recreating labels never increases retention.
        return $row->created_at->copy()->addDays(self::RETENTION_DAYS);
    }

    public function summary(SupportConversation $row, User $actor): ?array
    {
        if (! $this->enabled()) { return null; }
        $current = SupportConversation::query()->select(['id','moderation_state','purged_at','last_customer_id','last_manager_id','created_at','last_message_at'])->find($row->id);
        $user = $actor->fresh();
        if (! $current || ! $user || $current->purged_at || $this->expires($current)->lte(now())
            || Gate::forUser($user)->denies('moderate', $current)) { return null; }
        $sample = $current->datasetSample()->where('expires_at', '>', now())->first();

        $cutoff = $sample ? $this->cutoff(SupportClassifierState::query()->find(self::POLICY_ID)) : null;
        return [
            'time_excluded' => $sample !== null && ! $this->eligiblePeriod($sample, $current->created_at, $current->last_message_at, $cutoff),
            'purpose' => $sample?->purpose ?? '',
            'safety' => $sample?->safety ?? '',
            'reason' => $sample?->reason ?? '',
            'revision' => $sample?->revision ?? 0,
            'partition' => $sample?->partition,
            'message' => $this->contextMessage($current),
            'expires_at' => $this->expires($current)->format('d.m.Y'),
        ];
    }

    /** Both participants append monotonically under the same conversation row lock. */
    private function contextMessage(SupportConversation $row): int
    {
        return max((int) $row->last_customer_id, (int) $row->last_manager_id);
    }

    public function label(int $id, User $actor, string $purpose, string $safety, string $reason, int $revision, int $message): void
    {
        if (! $this->enabled()) { $this->reject('Разметка отключена.'); }
        DB::transaction(function () use ($id, $actor, $purpose, $safety, $reason, $revision, $message): void {
            $row = SupportConversation::query()->select(['id','moderation_state','purged_at','last_customer_id','last_manager_id','created_at'])
                ->lockForUpdate()->findOrFail($id);
            $user = $actor->fresh();
            abort_unless($user, 403);
            Gate::forUser($user)->authorize('moderate', $row);
            if (! isset(self::PURPOSES[$purpose], self::SAFETY[$safety], self::REASONS[$reason])
                || ($reason === 'insufficient_context' && ($purpose !== 'uncertain' || $safety !== 'uncertain'))) {
                $this->reject('Выберите допустимые метки и основание.');
            }

            if ($row->purged_at || $this->expires($row)->lte(now()) || ! $row->last_customer_id) {
                $this->reject('Срок разметки истёк или переписка очищена.');
            }
            $sample = $row->datasetSample()->first();
            // Reject stale conversation context even before an idempotent label replay.
            if ($message !== $this->contextMessage($row)) {
                $this->reject('Обращение или разметка изменились. Обновите карточку.');
            }
            // Idempotent repeat of exactly the current decision; no extra audit record.
            if ($sample && $sample->purpose === $purpose && $sample->safety === $safety && $sample->reason === $reason
                && $sample->source_message_id === $message) { return; }
            if ($revision !== ($sample?->revision ?? 0)) {
                $this->reject('Обращение или разметка изменились. Обновите карточку.');
            }
            if ($sample && ! $this->cutoff(SupportClassifierState::query()->lockForUpdate()->find(self::POLICY_ID))) {
                $this->reject('Политика выборки недоступна.');
            }
            $partition = $sample?->partition ?? $this->assignPartition($row);
            $version = ($sample?->revision ?? 0) + 1;
            if ($version > self::MAX_REVISIONS) { $this->reject('Достигнут предел корректировок разметки.'); }
            // Reuse the snapshot only for the same confirmed conversation context; a newly confirmed context needs a fresh snapshot.
            $signals = $sample && $sample->source_message_id === $message ? $sample->signals : $this->capture($row);
            $row->datasetSample()->updateOrCreate(['conversation_id' => $id], [
                'purpose' => $purpose, 'safety' => $safety, 'reason' => $reason, 'partition' => $partition,
                'dataset_version' => self::VERSION, 'revision' => $version, 'source_message_id' => $message, 'signals' => $signals,
                'expires_at' => $this->expires($row),
            ]);
            SupportModerationAction::create([
                'conversation_id' => $id, 'actor_id' => $user->id, 'action' => 'dataset_label', 'label_version' => $version,
                'reason_codes' => [$purpose, $safety, $reason],
            ]);
        }, 3);
    }

    private function assignPartition(SupportConversation $row): string
    {
        // Persist the boundary once. Group is the whole conversation, including every message and correction.
        // UTC, half-open split; never regenerate from a changing ID, random seed or rolling clock.
        // A missing policy with existing labels is a broken dataset, never a new rolling boundary.
        // On concurrent first labels, insertOrIgnore serializes the singleton policy creation.
        if (! SupportClassifierState::query()->whereKey(self::POLICY_ID)->exists()
            && SupportDatasetSample::query()->exists()) {
            $this->reject('Политика выборки недоступна.');
        }
        $initial = ['version' => self::VERSION, 'cutoff_utc' => now()->utc()->startOfDay()->addDays(14)->toIso8601String()];
        SupportClassifierState::query()->insertOrIgnore([
            'id' => self::POLICY_ID, 'statistics' => json_encode($initial, JSON_THROW_ON_ERROR),
            'version' => self::VERSION, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $state = SupportClassifierState::query()->lockForUpdate()->findOrFail(self::POLICY_ID);
        $cutoff = $this->cutoff($state);
        if (! $cutoff) { $this->reject('Политика выборки недоступна.'); }

        return $row->created_at->lt($cutoff) ? 'train' : 'validation';
    }

    private function cutoff(?SupportClassifierState $state): ?Carbon
    {
        $policy = $state?->statistics;
        if ($state?->version != self::VERSION || ($policy['version'] ?? null) !== self::VERSION
            || ! is_string($policy['cutoff_utc'] ?? null)) { return null; }
        try {
            $cutoff = Carbon::createFromFormat('Y-m-d\TH:i:sP', $policy['cutoff_utc']);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $cutoff && $cutoff->toIso8601String() === $policy['cutoff_utc'] && $cutoff->offset === 0 ? $cutoff : null;
    }

    private function eligiblePeriod(SupportDatasetSample $sample, ?Carbon $opened, ?Carbon $lastMessage, ?Carbon $cutoff): bool
    {
        // Whole immutable group; no relocation between partitions or post-cutoff label/signal leakage.
        // Timestamps and label snapshot are read in one report query, not separate identity/contact reads.
        if (! $cutoff || ! $opened || ! $lastMessage || ! $sample->created_at || ! $sample->updated_at
            || $lastMessage->lt($opened) || $sample->created_at->lt($opened) || $sample->updated_at->lt($sample->created_at)) {
            return false;
        }
        if ($sample->partition === 'train') {
            return $opened->lt($cutoff) && $lastMessage->lt($cutoff)
                && $sample->created_at->lt($cutoff) && $sample->updated_at->lt($cutoff);
        }
        return $sample->partition === 'validation' && $opened->gte($cutoff);
    }

    private function capture(SupportConversation $row): ?array
    {
        if (! config('support_chat.behavior_shadow_enabled', false)) { return null; }
        $signals = SupportBehaviorObservation::query()->whereKey($row->id)
            ->where('message_id', $row->last_customer_id)->where('feature_version', 1)
            ->where('expires_at', '>', now())->first(['signals'])?->signals;
        if (! is_array($signals) || ! array_is_list($signals) || count($signals) > count(self::SIGNALS)) { return null; }
        foreach ($signals as $value) {
            if (! is_string($value) || ! in_array($value, self::SIGNALS, true)) { return null; }
        }

        return array_values(array_intersect(self::SIGNALS, $signals));
    }

    /** Counts only; no export of actual chat rows. Refuse truncation rather than misrepresent quality. */
    public function report(): array
    {
        $rows = SupportDatasetSample::query()
            ->join('support_conversations', 'support_conversations.id', '=', 'support_dataset_samples.conversation_id')
            ->where('support_dataset_samples.dataset_version', self::VERSION)
            ->where('support_dataset_samples.expires_at', '>', now())->whereNull('support_conversations.purged_at')
            ->withCasts(['opened_at' => 'datetime', 'last_message_at' => 'datetime'])
            ->limit(self::REPORT_LIMIT + 1)->get([
                'partition','purpose','safety','reason','signals',
                'support_dataset_samples.created_at','support_dataset_samples.updated_at',
                'support_conversations.created_at as opened_at','support_conversations.last_message_at',
            ]);
        if ($rows->count() > self::REPORT_LIMIT) {
            return ['status' => 'limit_exceeded', 'limit' => self::REPORT_LIMIT];
        }
        $cutoff = $this->cutoff(SupportClassifierState::query()->find(self::POLICY_ID));
        if (! $cutoff) { return ['status' => 'policy_unavailable']; }
        $bucket = ['total' => 0, 'purpose' => array_fill_keys(array_keys(self::PURPOSES), 0), 'safety' => array_fill_keys(array_keys(self::SAFETY), 0), 'repetition_signal' => 0];
        $result = ['status' => 'ok', 'train' => $bucket, 'validation' => $bucket, 'excluded' => 0, 'excluded_temporal' => 0];
        foreach ($rows as $sample) {
            if (! $this->eligiblePeriod($sample, $sample->opened_at, $sample->last_message_at, $cutoff)) {
                $result['excluded']++;
                $result['excluded_temporal']++;
                continue;
            }
            if (! in_array($sample->partition, ['train','validation'], true) || ! isset(self::PURPOSES[$sample->purpose], self::SAFETY[$sample->safety])
                || $sample->purpose === 'uncertain' || $sample->safety === 'uncertain'
                || $sample->reason !== 'reviewed_context' || ! is_array($sample->signals) || ! array_is_list($sample->signals)
                || count($sample->signals) > count(self::SIGNALS) || count(array_filter($sample->signals, fn ($value) => is_string($value) && in_array($value, self::SIGNALS, true))) !== count($sample->signals)) {
                $result['excluded']++;
                continue;
            }
            if (count(array_unique($sample->signals)) !== count($sample->signals)) { $result['excluded']++; continue; }
            $partition = &$result[$sample->partition];
            $partition['total'] = ($partition['total'] ?? 0) + 1;
            foreach (['purpose', 'safety'] as $axis) {
                $category = $sample->$axis;
                $partition[$axis][$category] = ($partition[$axis][$category] ?? 0) + 1;
            }
            $partition['repetition_signal'] = ($partition['repetition_signal'] ?? 0) + (int) in_array('repetition_activity', $sample->signals, true);
            unset($partition);
        }

        return $result;
    }

    /** Called under conversation lock at confirmed purge or bounded TTL cleanup. */
    public function forget(int $id): void
    {
        SupportDatasetSample::query()->whereKey($id)->delete();
        SupportModerationAction::query()->where('conversation_id', $id)->where('action', 'dataset_label')->delete();
    }

    public function pruneExpired(int $limit = 200): int
    {
        $ids = SupportDatasetSample::query()->where('expires_at', '<=', now())
            ->orderBy('expires_at')->orderBy('conversation_id')->limit(max(1, min(500, $limit)))->pluck('conversation_id');
        $count = 0;
        foreach ($ids as $id) {
            $count += DB::transaction(function () use ($id): int {
                $row = SupportConversation::query()->select('id')->lockForUpdate()->find($id);
                if (! $row || ! $row->datasetSample()->where('expires_at', '<=', now())->exists()) { return 0; }
                $this->forget((int) $id);
                return 1;
            });
        }
        return $count;
    }

    /** Fixed safe taxonomy only, no arbitrary reason contents rendered from stored data. */
    public static function auditSummary(array $codes): string
    {
        return implode(' · ', [self::PURPOSES[$codes[0] ?? ''] ?? 'Не определено',
            self::SAFETY[$codes[1] ?? ''] ?? 'Не определено', self::REASONS[$codes[2] ?? ''] ?? 'Не определено']);
    }
}
