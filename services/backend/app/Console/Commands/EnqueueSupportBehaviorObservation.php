<?php

namespace App\Console\Commands;

use App\Services\SupportChat\BehaviorObservation;
use Illuminate\Console\Command;

/** Fixed optional ingress command: coarse envelope only, never raw message/customer data. */
final class EnqueueSupportBehaviorObservation extends Command
{
    protected $signature = 'support-chat:enqueue-behavior-shadow';
    protected $description = 'Admit one optional coarse support observation to the existing queue';

    public function handle(BehaviorObservation $service): int
    {
        // Bounded stdin from the fixed parent command; no arbitrary process arguments or payload logging.
        $raw = stream_get_contents(STDIN, 257);
        if (! is_string($raw) || strlen($raw) > 256) { return self::FAILURE; }
        try { $payload = json_decode($raw, true, 4, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { return self::FAILURE; }
        if (! is_array($payload) || ! array_is_list($payload) || count($payload) !== 6
            || ! is_int($payload[0]) || $payload[0] <= 0 || ! is_int($payload[1]) || $payload[1] <= 0
            || ! is_bool($payload[2]) || ! is_bool($payload[3]) || ! is_bool($payload[4])
            || ! is_int($payload[5]) || $payload[5] <= 0) { return self::FAILURE; }
        $service->enqueue(...$payload);
        return self::SUCCESS;
    }
}
