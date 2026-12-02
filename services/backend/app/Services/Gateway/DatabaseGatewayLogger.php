<?php

namespace App\Services\Gateway;

use App\Contracts\Gateway\GatewayLoggerInterface;
use App\Models\Gateway\GatewayLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class DatabaseGatewayLogger implements GatewayLoggerInterface
{
    public function log(
        string $gateway,
        string $action,
        string $message,
        array $meta = [],
        ?Model $loggable = null,
        string $channel = 'payment',
        string $level = 'info'
    ): void {
        $orderId = $meta['order_id'] ?? null;
        // Файл переживает откат транзакции, в которой может идти запись в базу.
        Log::channel('payments')->log($level, $gateway.'.'.$action.': '.$message, [...$meta, 'channel' => $channel,
            'loggable' => $loggable ? $loggable->getMorphClass().'#'.$loggable->getKey() : null]);
        GatewayLog::create([
            'gateway' => $gateway,
            'channel' => $channel,
            'action' => $action,
            'order_id' => $orderId,
            'message' => $message,
            'level' => $level,
            'meta' => $meta ?: null,
            'loggable_type' => $loggable ? $loggable->getMorphClass() : null,
            'loggable_id' => $loggable?->getKey(),
        ]);
    }
}
