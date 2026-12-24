<?php
namespace App\Console\Commands;

use Illuminate\Support\Facades\Log;

class ProcessCancellationRefunds extends \Illuminate\Console\Command
{
    protected $signature = 'orders:process-cancellation-refunds';
    protected $description = 'Reconcile and process enabled automatic cancellation refunds';
    public function handle(\App\Services\Order\AutomaticOrderRefunds $refunds): int
    {
        $otherGatewaysEnabled = config('orders.automatic_cancel_refunds');
        \App\Models\Order\RefundTask::where('status', 'manual_review')
            ->when(! $otherGatewaysEnabled, fn ($tasks) => $tasks->where(function ($eligible): void {
                if (config('orders.sberbank_auto_refunds')) {
                    $eligible->whereHas('order', fn ($orders) => $orders->cancelledDuringCooling());
                }
                $eligible->orWhereExists(fn ($pending) => $pending->selectRaw('1')->from('payment_refunds')
                    ->join('payments', 'payments.id', '=', 'payment_refunds.payment_id')
                    ->where('payments.payable_type', 'order')->whereColumn('payments.payable_id', 'order_refund_tasks.order_id')
                    ->where('payment_refunds.gateway', 'sberbank_acquiring')->where('payment_refunds.status', 'in_progress'));
            }))
            ->orderBy('updated_at')->limit(20)->get()
            ->each(function ($task) use ($refunds): void {
                $task->touch();
                try { $refunds->execute($task->order_id); }
                catch (\Throwable $error) {
                    report($error);
                    Log::channel('payments')->error('Ошибка автовозврата после отмены заказа: '.$error->getMessage(), ['order_id' => $task->order_id, 'exception' => $error]);
                }
            });
        return self::SUCCESS;
    }
}
