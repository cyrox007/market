<?php

namespace App\Services\SupportChat;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/** Допуск ожидания не блокирует запрос и разделяется всеми PHP workers. */
final class WaitAdmission
{
    public function acquire(string $sessionId, int $wait): ?WaitLease
    {
        $budget = max(0, min(64, (int) config('support_chat.long_poll_worker_budget', 4)));
        $max = max(0, min(32, $budget - 2, (int) config('support_chat.long_poll_max_waiters', 1)));
        if ($max === 0 || $wait <= 0) { return null; }
        $store = config('support_chat.long_poll_store') ?: config('cache.default');
        $driver = config('cache.stores.'.$store.'.driver');
        // Файловые lease допустимы только для односерверного синтетического контура.
        if (! in_array($driver, ['database', 'redis'], true) && ! ($driver === 'file' && app()->environment('local', 'testing'))) { return null; }
        $session = null; $slot = null; $acquired = false;
        try {
            $cache = Cache::store($store);
            $key = hash_hmac('sha256', $sessionId, (string) config('app.key'));
            $ttl = min(20, $wait) + 10;
            $session = $cache->lock('support-chat:wait:session:'.$key, $ttl);
            if (! $session->get()) { return null; }
            $acquired = true;
            for ($i = 0; $i < $max; $i++) {
                $candidate = $cache->lock('support-chat:wait:slot:'.$i, $ttl);
                if ($candidate->get()) { $slot = $candidate; return new WaitLease($session, $slot); }
            }
        } catch (\Throwable) {
            // Недоступное или негарантированно общее хранилище не открывает неограниченное ожидание.
        } finally {
            if ($acquired && $slot === null && $session instanceof Lock) {
                try { $session->release(); } catch (\Throwable) {}
            }
        }
        return null;
    }
}
