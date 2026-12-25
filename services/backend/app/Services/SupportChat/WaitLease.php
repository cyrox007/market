<?php

namespace App\Services\SupportChat;

use Illuminate\Contracts\Cache\Lock;

/** Два адресных lease принадлежат только одному ожидающему запросу. */
final class WaitLease
{
    private bool $released = false;

    public function __construct(private Lock $session, private Lock $slot) {}

    public function release(): void
    {
        if ($this->released) { return; }
        $this->released = true;
        // release проверяет владельца аренды. TTL ограничивает ожидание даже после аварийного выхода.
        try { $this->slot->release(); } catch (\Throwable) {}
        try { $this->session->release(); } catch (\Throwable) {}
    }
}
