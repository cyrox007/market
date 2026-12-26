<?php

namespace App\Services\SupportChat;

use App\Jobs\ObserveSupportBehavior;
use App\Models\SupportBehaviorObservation;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * F02: наблюдение без влияния на существующее решение F01.
 * Не читает тело сообщения, контакты, профиль, IP, fingerprint или секрет сессии.
 */
final class BehaviorObservation
{
    private const VERSION = 1;

    private const RETENTION_DAYS = 7;

    private const MAX_RECENT_STARTS = 6;

    public const JOB_TTL_SECONDS = 300;

    public const MAX_QUEUE_DEPTH = 100;

    public const INGRESS_TIMEOUT_SECONDS = 2;

    public const INGRESS_QUEUED = 0;
    public const INGRESS_DISABLED_OR_EXPIRED = 2;
    public const INGRESS_ADMISSION_BUSY = 3;
    public const INGRESS_BACKLOGGED = 4;
    public const INGRESS_COALESCED = 5;
    public const INGRESS_STORAGE_FAILURE = 6;

    private const LABELS = [
        'message_activity' => 'Повышенная частота сообщений',
        'repetition_activity' => 'Повторы сообщений',
        'conversation_activity' => 'Несколько недавних обращений',
    ];

    /** Register only a coarse optional envelope while committing the ordinary message. */
    public function afterCustomerMessage(int $conversationId, int $messageId, int $recent, int $repeats, bool $guest): void
    {
        if (! $this->ingressEnabled()) {
            return;
        }
        $payload = [$conversationId, $messageId, $recent >= 4, $repeats >= 1, $guest, now()->timestamp + self::JOB_TTL_SECONDS];
        try {
            DB::afterCommit(function () use ($payload): void {
                if (app()->runningInConsole()) {
                    $this->enqueue(...$payload);
                    return;
                }
                // Laravel sends/flushed the response before application termination (FPM: fastcgi_finish_request).
                // No optional cache lock, queue I/O or diagnostics in the customer's request transaction.
                app()->terminating(fn () => $this->dispatchBounded($payload));
            });
        } catch (\Throwable $failure) {
            if (app()->runningInConsole()) { $this->reportFailure($failure); }
        }
    }

    private function ingressEnabled(): bool
    {
        $connection = (string) config('queue_workers.connection', 'database');
        $store = (string) config('cache.default');
        return (bool) config('support_chat.behavior_shadow_enabled', false)
            && in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            && in_array('default', (array) config('queue_workers.queues', []), true)
            && in_array(config('cache.stores.'.$store.'.driver'), ['database', 'redis'], true);
    }

    /** The optional ingress child alone may touch queue/cache; enforce a wall-clock budget, not a DB lock hint. */
    private function dispatchBounded(array $payload): void
    {
        $process = null;
        try {
            if (! $this->ingressEnabled() || now()->timestamp >= $payload[5]) { $this->ingressFixtureStatus('disabled_or_expired'); return; }
            if (! function_exists('proc_open')) { $this->ingressFixtureStatus('proc_open_unavailable'); return; }
            // Unsupported HTTP SAPIs without a response finish primitive skip optional work.
            if (PHP_SAPI !== 'cli-server' && ! function_exists('fastcgi_finish_request') && ! function_exists('litespeed_finish_request')) { return; }
            $candidate = (new PhpExecutableFinder())->find(false);
            $binary = $candidate ? realpath($candidate) : false;
            // PHP-FPM's PHP_BINARY can be the FPM daemon; accept only the standard CLI executable.
            if (! $binary || ! is_executable($binary) || ! preg_match('/^php(?:[0-9]+(?:\.[0-9]+)*)?(?:\.exe)?$/iD', basename($binary))) { $this->ingressFixtureStatus('cli_unavailable'); return; }
            $process = new Process([$binary, base_path('artisan'), 'support-chat:enqueue-behavior-shadow', '--no-interaction'],
                // The Symfony default env intersects getenv() with $_SERVER. Under GPCS/FPM
                // this can drop the process-only flag, database or queue overrides read by Laravel.
                // Preserve local process environment, never request metadata or CLI arguments.
                base_path(), getenv(null, true), json_encode($payload, JSON_THROW_ON_ERROR), self::INGRESS_TIMEOUT_SECONDS);
            $process->disableOutput();
            $exit = $process->run(); // Symfony enforces the deadline and kills/reaps the fixed command on timeout.
            $this->ingressFixtureStatus(match ($exit) {
                self::INGRESS_QUEUED => 'queued',
                self::INGRESS_DISABLED_OR_EXPIRED => 'disabled_or_expired',
                self::INGRESS_ADMISSION_BUSY => 'admission_busy',
                self::INGRESS_BACKLOGGED => 'queue_backlogged',
                self::INGRESS_COALESCED => 'coalesced',
                self::INGRESS_STORAGE_FAILURE => 'storage_failure',
                default => 'child_exit_nonzero',
            });
        } catch (ProcessTimedOutException) {
            $this->ingressFixtureStatus('child_timeout');
        } catch (\Throwable) {
            $this->ingressFixtureStatus('child_unavailable');
            // No sync fallback, retry or potentially blocking parent log. The child logs its typed storage failure.
        } finally {
            try { if ($process?->isRunning()) { $process->stop(0); } } catch (\Throwable) { /* Optional, never break termination. */ }
        }
    }

    /** Synthetic CLI-server diagnostics only; never log envelopes, paths, exceptions or production failures here. */
    private function ingressFixtureStatus(string $status): void
    {
        if (PHP_SAPI === 'cli-server' && app()->environment('testing')) { error_log('SUPPORT_INGRESS_FIXTURE result='.$status); }
    }

    /** Called by the dedicated CLI ingress and console fixtures; observation is still the existing queue worker. */
    public function enqueue(int $conversationId, int $messageId, bool $activity, bool $repetition, bool $guest, int $expiresAt): int
    {
        if (! $this->ingressEnabled() || $expiresAt <= now()->timestamp || $expiresAt > now()->timestamp + self::JOB_TTL_SECONDS) { return self::INGRESS_DISABLED_OR_EXPIRED; }
        try {
            $connection = (string) config('queue_workers.connection', 'database');
            $store = (string) config('cache.default');
            $admission = Cache::store($store)->lock('support_behavior_ingress_v1', 5);
            if (! $admission->get()) { return self::INGRESS_ADMISSION_BUSY; }
            try {
                if ($this->queueBacklogged($connection)) { return self::INGRESS_BACKLOGGED; }
                $lock = Cache::store($store)->lock(self::jobKey($conversationId), self::JOB_TTL_SECONDS);
                if (! $lock->get()) { return self::INGRESS_COALESCED; }
                try {
                    ObserveSupportBehavior::dispatch($conversationId, $messageId, $activity, $repetition, $guest,
                        $expiresAt, $store, $lock->owner())->onConnection($connection)->onQueue('default');
                    return self::INGRESS_QUEUED;
                } catch (\Throwable $failure) {
                    $lock->release();
                    throw $failure;
                }
            } finally {
                $admission->release();
            }
        } catch (\Throwable $failure) {
            $this->reportFailure($failure);
            return self::INGRESS_STORAGE_FAILURE;
        }
    }

    private function queueBacklogged(string $connection): bool
    {
        $config = config('queue.connections.'.$connection);
        if ($config['driver'] === 'database') {
            // Индекс queue: читаем только ограниченный префикс ID, не payload и не полный COUNT очереди.
            return DB::connection($config['connection'] ?? null)->table($config['table'])
                ->where('queue', 'default')->limit(self::MAX_QUEUE_DEPTH)->pluck('id')->count() >= self::MAX_QUEUE_DEPTH;
        }
        // Redis queue size использует только длины/кардинальности штатных структур.
        return Queue::connection($connection)->size('default') >= self::MAX_QUEUE_DEPTH;
    }

    private static function jobKey(int $conversationId): string
    {
        return 'support_behavior_observation_v1:'.$conversationId;
    }

    /** Задание работает только в штатном worker, не в HTTP; в очереди только категориальные признаки. */
    public function process(ObserveSupportBehavior $job): void
    {
        try {
            if (! config('support_chat.behavior_shadow_enabled', false) || now()->timestamp >= $job->expiresAt) {
                return;
            }
            $this->observe($job->conversationId, $job->messageId, $job->activity, $job->repetition, $job->guest, $job->expiresAt - self::JOB_TTL_SECONDS);
        } catch (\Throwable $failure) {
            $this->reportFailure($failure);
        } finally {
            try {
                // Старый worker не снимает новую аренду после её истечения.
                Cache::store($job->cacheStore)->restoreLock(self::jobKey($job->conversationId), $job->lockOwner)->release();
            } catch (\Throwable $failure) {
                $this->reportFailure($failure);
            }
        }
    }

    private function observe(int $conversationId, int $messageId, bool $activity, bool $repetition, bool $guest, int $capturedAt): void
    {
        $connection = DB::connection();
        $mysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $previous = null;
        try {
            if ($mysql) {
                // MySQL 5.7/8 и MariaDB: обычный FOR UPDATE, ожидание только в worker, не более 1с на lock.
                $previous = $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS row_wait, @@SESSION.lock_wait_timeout AS metadata_wait', [], false);
                $connection->statement('SET SESSION innodb_lock_wait_timeout = 1');
                $connection->statement('SET SESSION lock_wait_timeout = 1');
            }
            $connection->transaction(function () use ($conversationId, $messageId, $activity, $repetition, $guest, $capturedAt): void {
                $row = SupportConversation::query()->select(['id', 'owner_id', 'guest_digest', 'last_customer_id', 'purged_at'])
                    ->lockForUpdate()->find($conversationId);
                // Запоздалое вычисление не изменяет последний снимок; не склеиваем гостя с новым контекстом покупателя.
                if (! $row || $row->purged_at || $row->last_customer_id !== $messageId
                    || ($row->owner_id === null) !== $guest || ($guest && $row->guest_digest === null)) {
                    return;
                }

                // Тот же scope, что у чата. Считаем только ограниченный набор недавних начал диалога в SQL.
                // Никаких новых идентификаторов и общего поиска по контактам/другим пользователям.
                $at = now()->setTimestamp($capturedAt);
                $bounded = SupportConversation::query()->customer($row->owner_id, $row->guest_digest)
                    ->whereBetween('created_at', [$at->copy()->subMinutes(20), $at])
                    ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_RECENT_STARTS)->select('id');
                $starts = DB::query()->fromSub($bounded->toBase(), 'recent_support_starts')->count();

                // Одинаковая версия правил для гостя и покупателя. Категория нужна только для будущей отдельной проверки качества.
                // Храним не числа и не признаки текста, а наличие обобщённых сигналов.
                $signals = [];
                if ($activity) {
                    $signals[] = 'message_activity';
                }
                if ($repetition) {
                    $signals[] = 'repetition_activity';
                }
                if ($starts >= 3) {
                    $signals[] = 'conversation_activity';
                }
                SupportBehaviorObservation::query()->upsert([[
                    'conversation_id' => $row->id, 'message_id' => $messageId,
                    'source_type' => $guest ? 'guest' : 'buyer',
                    'feature_version' => self::VERSION, 'signals' => json_encode($signals, JSON_THROW_ON_ERROR),
                    'expires_at' => $at->copy()->addDays(self::RETENTION_DAYS),
                ]], ['conversation_id'], ['message_id', 'source_type', 'feature_version', 'signals', 'expires_at', 'created_at', 'updated_at']);
            });
        } finally {
            if ($previous !== null) {
                try {
                    $connection->statement('SET SESSION innodb_lock_wait_timeout = '.(int) $previous->row_wait);
                    $connection->statement('SET SESSION lock_wait_timeout = '.(int) $previous->metadata_wait);
                } catch (\Throwable $failure) {
                    // Не отдаём соединение с изменёнными параметрами следующему заданию.
                    $connection->disconnect();
                    throw $failure;
                }
            }
        }
    }

    /** Current snapshot for either consumer, with the same message, feature version, lifetime and owner context. */
    public function currentObservation(SupportConversation $current): ?SupportBehaviorObservation
    {
        if (! config('support_chat.behavior_shadow_enabled', false) || $current->purged_at) {
            return null;
        }
        $observation = SupportBehaviorObservation::query()->where('conversation_id', $current->id)
            ->where('message_id', $current->last_customer_id)->where('feature_version', self::VERSION)
            ->where('expires_at', '>', now())->first();

        return $observation && $observation->source_type === ($current->owner_id === null ? 'guest' : 'buyer')
            ? $observation : null;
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
            $current = SupportConversation::query()->select(['id', 'owner_id', 'moderation_state', 'purged_at', 'last_customer_id'])->find($row->id);
            $user = $actor->fresh();
            if (! $current || ! $user || $current->purged_at || Gate::forUser($user)->denies('moderate', $current)) {
                return null;
            }
            $observation = $this->currentObservation($current);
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
