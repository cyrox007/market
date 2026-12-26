<?php

namespace Tests\Feature\Services;

use App\Models\CustomerNotificationEvent;
use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use App\Models\User;
use App\Services\Order\AutomaticOrderRefunds;
use App\Services\Order\CustomerOrderPresentation;
use App\Services\Payment\RaiffeisenEcomClient;
use App\Services\Payment\RaiffeisenEcomClientFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

final class LegacyRaiffeisenRefundEvidenceTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['mail.default'=>'array', 'customer_notifications.mail.extended'=>true]);
        $this->directory = sys_get_temp_dir().'/raif-evidence-fixture-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        config(['logging.channels.payments.path'=>$this->directory.'/payments.log']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $path) { unlink($path); }
        rmdir($this->directory);
        parent::tearDown();
    }

    private function order(float $paid = 100, string $gateway = 'raiffeisen_ecom'): array
    {
        $user = User::factory()->create();
        $order = Order::factory()->create(['user_id'=>$user->id,'status'=>'cancelled','total'=>$paid,'contact_email'=>'synthetic@example.test']);
        $method = PaymentMethod::firstOrCreate(['code'=>'fixture-'.$gateway],['name'=>'Synthetic card','gateway'=>$gateway]);
        $payment = $order->payments()->create(['payment_method_id'=>$method->id,'currency'=>'RUB','amount'=>$paid,'amount_paid'=>$paid,'status'=>'paid']);
        return [$user,$order,$payment];
    }

    private function refund($payment, string $reference, string $status='completed', string $gateway='raiffeisen_ecom', array $meta=[]): PaymentRefund
    {
        return PaymentRefund::create(['payment_id'=>$payment->id,'refund_id'=>$reference,'amount'=>100,'status'=>$status,'gateway'=>$gateway,'meta'=>$meta]);
    }

    private function line(Order $order, string $reference, string $status='COMPLETED', ?string $message=null): string
    {
        // The exact existing production Monolog formatter, synthetic context only.
        $formatter = new LineFormatter(null,'Y-m-d H:i:s',true,true,true);
        return $formatter->format(new LogRecord(
            now()->toDateTimeImmutable(), app()->environment(), Level::Info,
            $message ?? 'Проверен статус возврата Райффайзена',
            ['order_id'=>$order->id,'refund_id'=>$reference,'bank_status'=>$status],
        ));
    }

    private function write(string $day, string $contents): void
    {
        file_put_contents($this->directory.'/payments-'.$day.'.log',$contents);
    }

    public function test_upgrade_adopts_only_original_evidence_without_replaying_events_or_changing_finance(): void
    {
        config(['activity_audit.enabled'=>true]);
        $this->travelTo(now()->subDays(2)->startOfDay()->addHours(12));
        [$user,$order,$payment] = $this->order(200);
        $confirmed = $this->refund($payment,'RF-synthetic-confirmed','completed','raiffeisen_ecom',['api_response'=>['refundStatus'=>'PENDING'],'refund_status'=>'PENDING']);
        $unknown = $this->refund($payment,'RF-synthetic-unproven');
        $line = $this->line($order,$confirmed->refund_id);
        $day = now()->format('Y-m-d');
        $this->write($day,$line.$line);
        $before = $confirmed->fresh()->getRawOriginal();
        $auditCount = \App\Models\ActivityAuditEvent::where('event_type','refund.updated')->count();
        $this->travelBack();
        $this->withToken($user->createToken('fixture')->plainTextToken);
        $this->getJson('/api/v1/orders/'.$order->id)->assertOk()
            ->assertJsonPath('order.presentation.payment.amount_refunded',0)
            ->assertJsonPath('order.presentation.payment.refund_status','pending');
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day])
            ->expectsOutput('{"mode":"dry-run","matched":1,"unchanged":0,"unmatched":0,"rejected":0,"applied":0}')->assertExitCode(0);
        $this->assertSame($before,$confirmed->fresh()->getRawOriginal());
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day,'--apply'=>true])
            ->expectsOutput('{"mode":"apply","matched":1,"unchanged":0,"unmatched":0,"rejected":0,"applied":1}')->assertExitCode(0);
        $confirmed->refresh();
        $this->assertSame('PENDING',$confirmed->meta['api_response']['refundStatus']);
        $this->assertSame('legacy_raiffeisen_reconcile_log',$confirmed->meta['customer_refund_confirmation']['source']);
        $this->assertSame(hash('sha256',rtrim($line,"\r\n")),$confirmed->meta['customer_refund_confirmation']['log_line_sha256']);
        $this->assertTrue($confirmed->isConfirmedForCustomer());
        $this->assertFalse($unknown->fresh()->isConfirmedForCustomer());
        foreach (['status','payment_id','refund_id','amount','gateway','updated_at'] as $field) {
            $this->assertSame($before[$field],$confirmed->getRawOriginal($field));
        }
        $this->assertSame('paid',$payment->fresh()->getRawOriginal('status'));
        $this->assertSame('cancelled',$order->fresh()->status);
        $after = $confirmed->getRawOriginal();
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day,'--apply'=>true])
            ->expectsOutput('{"mode":"apply","matched":0,"unchanged":1,"unmatched":0,"rejected":0,"applied":0}')->assertExitCode(0);
        $this->assertSame($after,$confirmed->fresh()->getRawOriginal());
        $this->assertDatabaseMissing('customer_notification_events',['type'=>'order.refund_confirmed']);
        $this->assertDatabaseCount('customer_notification_deliveries',0);
        $this->assertSame($auditCount, \App\Models\ActivityAuditEvent::where('event_type','refund.updated')->count());
        $this->getJson('/api/v1/orders/'.$order->id)->assertOk()
            ->assertJsonPath('order.presentation.payment.amount_refunded',100)
            ->assertJsonPath('order.presentation.payment.refund_status','pending')
            ->assertDontSee('legacy_raiffeisen_reconcile_log')->assertDontSee('log_line_sha256');
        $this->getJson('/api/v1/orders?view=compact')->assertOk()
            ->assertJsonPath('data.0.presentation.payment.amount_refunded',100)
            ->assertJsonPath('data.0.presentation.payment.refund_status','pending');
    }

    public function test_mismatched_ambiguous_failed_untrusted_and_out_of_time_records_are_rejected(): void
    {
        $this->travelTo(now()->subDays(3)->startOfDay()->addHours(12));
        [, $order,$payment] = $this->order(1000);
        [, $other,$otherPayment] = $this->order();
        [, $wrongGatewayOrder,$wrongGatewayPayment] = $this->order(100,'sberbank_acquiring');
        $wrongOrder = $this->refund($payment,'RF-wrong-order');
        $wrongGateway = $this->refund($wrongGatewayPayment,'RF-wrong-gateway','completed','sberbank_acquiring');
        $pending = $this->refund($payment,'RF-pending','in_progress');
        $conflict = $this->refund($payment,'RF-conflicting-terminal');
        $unknown = $this->refund($payment,'RF-not-evidence','completed','raiffeisen_ecom',['refund_status'=>'COMPLETED','webhook_data'=>['refundStatus'=>'COMPLETED']]);
        $ambiguous = $this->refund($payment,'RF-ambiguous');
        $payment2 = $order->payments()->create(['payment_method_id'=>$payment->payment_method_id,'currency'=>'RUB','amount'=>100,'amount_paid'=>100,'status'=>'paid']);
        $ambiguous2 = $this->refund($payment2,'RF-ambiguous');
        $day = now()->format('Y-m-d');
        $lines = $this->line($other,$wrongOrder->refund_id).$this->line($wrongGatewayOrder,$wrongGateway->refund_id)
            .$this->line($order,$pending->refund_id).$this->line($order,$conflict->refund_id)
            .$this->line($order,$conflict->refund_id,'FAILED').$this->line($order,$unknown->refund_id,'COMPLETED','Возврат создан в Raif API')
            .$this->line($order,$ambiguous->refund_id).$this->line($order,'RF-later');
        $this->travel(2)->hours();
        $later = $this->refund($payment,'RF-later');
        $this->write($day,$lines);
        $this->travelBack();
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day,'--apply'=>true])
            ->expectsOutput('{"mode":"apply","matched":0,"unchanged":0,"unmatched":1,"rejected":5,"applied":0}')->assertExitCode(0);
        foreach ([$wrongOrder,$wrongGateway,$pending,$conflict,$unknown,$ambiguous,$ambiguous2,$later] as $refund) {
            $this->assertFalse($refund->fresh()->isConfirmedForCustomer());
            $this->assertArrayNotHasKey('customer_refund_confirmation',$refund->fresh()->meta ?? []);
        }
        $this->assertDatabaseMissing('customer_notification_events',['type'=>'order.refund_confirmed']);
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>'../payments'])->assertExitCode(1);
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>now()->format('Y-m-d')])->assertExitCode(1);
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>now()->subDays(20)->format('Y-m-d')])->assertExitCode(1);
    }

    public function test_file_boundary_rejects_symlink_and_oversize_without_changes(): void
    {
        $this->travelTo(now()->subDays(4)->startOfDay()->addHours(12));
        [, $order,$payment] = $this->order();
        $refund = $this->refund($payment,'RF-bounded');
        $day = now()->format('Y-m-d');
        $line = $this->line($order,$refund->refund_id);
        $this->travelBack();
        $other = $this->directory.'/other-fixture.log';
        file_put_contents($other,$line);
        $path = $this->directory.'/payments-'.$day.'.log';
        symlink($other,$path);
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day,'--apply'=>true])->assertExitCode(1);
        unlink($path);
        $file = fopen($path,'wb');
        fwrite($file,$line);
        ftruncate($file,32*1024*1024+1);
        fclose($file);
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day,'--apply'=>true])->assertExitCode(1);
        $this->assertFalse($refund->fresh()->isConfirmedForCustomer());
        $this->assertDatabaseMissing('customer_notification_events',['type'=>'order.refund_confirmed']);
        // Fragment of an oversized physical line is not a trusted log record.
        $this->write($day,str_repeat('x',9000).$line);
        $this->artisan('payments:recover-raiffeisen-refund-evidence',['date'=>$day,'--apply'=>true])
            ->expectsOutput('{"mode":"apply","matched":0,"unchanged":0,"unmatched":0,"rejected":0,"applied":0}')->assertExitCode(0);
        $this->assertFalse($refund->fresh()->isConfirmedForCustomer());
    }

    public function test_new_pending_raiffeisen_reconciliation_persists_actual_status_and_deduplicates_mail(): void
    {
        config(['orders.automatic_cancel_refunds'=>true]);
        [$user,$order,$payment] = $this->order();
        $refund = $this->refund($payment,'RF-new-synthetic','in_progress','raiffeisen_ecom',['api_response'=>['refundStatus'=>'PENDING']]);
        $client = \Mockery::mock(RaiffeisenEcomClient::class);
        $client->shouldReceive('getRefundStatus')->twice()->with($order->number,$refund->refund_id)
            ->andReturn(['refundStatus'=>'PENDING'],['refundStatus'=>'COMPLETED']);
        $client->shouldNotReceive('createRefund');
        $factory = \Mockery::mock(RaiffeisenEcomClientFactory::class);
        $factory->shouldReceive('createForPayment')->times(3)->andReturn($client);
        $this->app->instance(RaiffeisenEcomClientFactory::class,$factory);
        $service = app(AutomaticOrderRefunds::class);
        $service->execute($order->id);
        $this->assertFalse($refund->fresh()->isConfirmedForCustomer());
        $this->assertArrayNotHasKey('customer_refund_confirmation',$refund->fresh()->meta);
        $this->assertDatabaseMissing('customer_notification_events',['type'=>'order.refund_confirmed']);
        $service->execute($order->id);
        $service->execute($order->id);
        $refund->refresh();
        $this->assertTrue($refund->isConfirmedForCustomer());
        $this->assertSame('raiffeisen_status_api',$refund->meta['customer_refund_confirmation']['source']);
        $this->assertSame('COMPLETED',$refund->meta['bank_status']);
        $this->assertSame('PENDING',$refund->meta['api_response']['refundStatus']);
        $this->assertSame(1, CustomerNotificationEvent::where('type','order.refund_confirmed')->count());
        $this->assertSame(1, CustomerNotificationEvent::where('type','order.refund_confirmed')->sole()->deliveries()->count());
        $this->assertSame(1,PaymentRefund::count());
        $this->withToken($user->createToken('fixture')->plainTextToken)
            ->getJson('/api/v1/orders/'.$order->id)->assertOk()
            ->assertJsonPath('order.presentation.payment.amount_refunded',100)
            ->assertJsonPath('order.presentation.payment.refund_status','completed');
    }
}
