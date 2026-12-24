<?php

namespace App\Session;

use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;

/** Сессии в кеше: срок жизни задаётся при каждой записи по вошедшему пользователю. */
class OperatorCacheSessionHandler extends CacheBasedSessionHandler
{
    public function write($sessionId, $data): bool
    {
        return $this->cache->put($sessionId, $data, OperatorSessionLifetime::minutesFor(Auth::guard('web')->user()) * 60);
    }
}
