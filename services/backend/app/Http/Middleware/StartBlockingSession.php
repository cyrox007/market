<?php

namespace App\Http\Middleware;

use App\Session\OperatorSessionLifetime;
use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Изменяющие запросы одной сессии идут по очереди: параллельная запись затёрла бы сессию устаревшим снимком.
 * GET/HEAD идут параллельно: сессию записывают, если изменили её, а иначе продлевают срок жизни.
 */
class StartBlockingSession extends StartSession
{
    protected function getCookieExpirationDate(): \DateTimeInterface|int
    {
        if (! config('session.expire_on_close')) {
            return now()->addMinutes(OperatorSessionLifetime::minutesFor(request()->user('web')));
        }

        return parent::getCookieExpirationDate();
    }

    /** Запись в сессию длится миллисекунды; ожидание ограничено, чтобы зависший запрос держал соседние недолго. */
    private const WAIT_SECONDS = 3;

    private const LOCK_SECONDS = 10;

    private array $startedWith = [];

    public function __construct(SessionManager $manager)
    {
        parent::__construct($manager, fn () => app(CacheFactory::class));
    }

    public function handle($request, Closure $next)
    {
        if (! $this->sessionConfigured()) {
            return $next($request);
        }

        $session = $this->getSession($request);

        if ($this->isReadOnly($request)) {
            return $this->handleStatefulRequest($request, $session, $next);
        }

        return $this->handleRequestWhileBlocking($request, $session, $next);
    }

    /** Не начинаем изменяющий запрос без полученной блокировки. */
    protected function handleRequestWhileBlocking(Request $request, $session, Closure $next)
    {
        $lockStarted = microtime(true);
        \App\Services\Diagnostics\HttpRequestTrace::current()?->checkpoint('session_lock_wait');
        $lockFailure = null;
        try {
            $lock = $this->cache($this->manager->blockDriver())
                ->lock('session:'.$session->getId(), self::LOCK_SECONDS)
                ->betweenBlockedAttemptsSleepFor(50);
            $lock->block(self::WAIT_SECONDS);
        } catch (Throwable $e) {
            $lockFailure = $e;
            $lock = null;
        }
        if ($request->attributes->has('operator_diagnostic') || $request->attributes->has(\App\Services\Diagnostics\HttpRequestTrace::ATTRIBUTE)) {
            $request->attributes->set('operator_lock_wait_ms', (int) round((microtime(true) - $lockStarted) * 1000));
            $request->attributes->set('operator_lock_acquired', $lock !== null);
        }

        \App\Services\Diagnostics\HttpRequestTrace::current()?->checkpoint('session_lock_finished');
        if ($lockFailure !== null) {
            $request->attributes->set('session_lock_rejected', true);
            $request->attributes->set('operator_diagnostic_exception', $lockFailure::class);
            // Не вызываем report()/auth(): сессия ещё не открыта, и даже
            // диагностика не должна создавать новый CSRF-токен.
            if (! $lockFailure instanceof LockTimeoutException) {
                try {
                    logger()->warning('Хранилище блокировки сессии недоступно.', ['exception_class' => $lockFailure::class]);
                } catch (Throwable) {
                    // Проблема журналирования не должна менять ответ.
                }
            }

            return response()->json(['message' => 'Сеанс занят. Повторите действие.'], 503, [
                'Retry-After' => '1',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        try {
            return $this->handleStatefulRequest($request, $session, $next);
        } finally {
            $lock?->release();
        }
    }

    protected function isReadOnly(Request $request): bool
    {
        return $request->isMethodSafe();
    }

    protected function startSession(Request $request, $session)
    {
        $session = parent::startSession($request, $session);
        $this->startedWith = $session->all();

        return $session;
    }

    protected function storeCurrentUrl(Request $request, $session)
    {
        // Предыдущий URL нужен только веб-формам.
    }

    protected function saveSession($request)
    {
        if (! $this->isReadOnly($request) || $this->manager->driver()->all() !== $this->startedWith) {
            parent::saveSession($request);

            return;
        }

        // Сессии ещё нет в хранилище: запись сохраняет CSRF-токен выданной страницы.
        if (! $this->touchSession($this->manager->driver()->getId())) {
            parent::saveSession($request);
        }
    }

    /** Продлевает срок жизни сессии; false — сессии в хранилище нет. */
    protected function touchSession(string $id): bool
    {
        $handler = $this->manager->driver()->getHandler();

        if ($handler instanceof CacheBasedSessionHandler && $handler->getCache()->getStore() instanceof RedisStore) {
            $store = $handler->getCache()->getStore();

            return (bool) $store->connection()->expire(
                $store->getPrefix().$id,
                OperatorSessionLifetime::minutesFor(request()->user('web')) * 60,
            );
        }

        if ($handler instanceof DatabaseSessionHandler) {
            $sessions = DB::connection(config('session.connection'))->table(config('session.table'))->where('id', $id);

            return $sessions->clone()->update(['last_activity' => time()]) > 0 || $sessions->exists();
        }

        $this->manager->driver()->save();

        return true;
    }
}
