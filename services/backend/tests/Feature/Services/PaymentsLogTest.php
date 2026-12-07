<?php

namespace Tests\Feature\Services;

use App\Contracts\Gateway\GatewayLoggerInterface;
use App\Models\Gateway\GatewayLog;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PaymentsLogTest extends TestCase
{
    public function test_unwritable_payments_log_does_not_break_gateway_logging(): void
    {
        config(['logging.channels.payments.path' => '/proc/payments-log-test/payments.log']);
        Log::forgetChannel('payments');

        app(GatewayLoggerInterface::class)->log('sberbank_acquiring', 'callback_success', 'Оплата получена', ['order_id' => null]);

        $this->assertSame(1, GatewayLog::where('action', 'callback_success')->count());
    }
}
