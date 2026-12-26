<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Models\Order\Order;
use App\Models\Payment\PaymentMethod;
use App\Models\Payment\PaymentRefund;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Offline recovery of the original evidence emitted by the old status GET.
 * Not a bank client, not a financial transition and never a notification source.
 */
final class LegacyRaiffeisenRefundEvidence
{
    private const MAX_BYTES = 32 * 1024 * 1024;
    private const MAX_GROUPS = 1000;
    private const MAX_LINE = 8192;
    private const MESSAGE = 'Проверен статус возврата Райффайзена';

    /** @return array{matched:int,unchanged:int,unmatched:int,rejected:int,applied:int} */
    public function recover(string $day, bool $apply): array
    {
        $records = $this->readRotatedLog($day);
        $counts = ['matched'=>0, 'unchanged'=>0, 'unmatched'=>0, 'rejected'=>0, 'applied'=>0];
        foreach ($records as $record) {
            if ($record['conflict']) {
                $counts['rejected']++;
                continue;
            }
            if (! isset($record['observed_at'])) { continue; }
            $result = $apply
                ? DB::transaction(fn () => $this->match($record, true), 3)
                : $this->match($record, false);
            $counts[$result]++;
            if ($result === 'applied') { $counts['matched']++; }
        }
        return $counts;
    }

    /** Only the configured rotating payment log, not arbitrary supplied paths. */
    private function readRotatedLog(string $day): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)) {
            throw new \DomainException('Укажите дату в формате YYYY-MM-DD.');
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, config('app.timezone'));
        } catch (\Throwable) { $date = null; }
        if (! $date || $date->format('Y-m-d') !== $day || $date->gte(now()->startOfDay())) {
            throw new \DomainException('Укажите завершённый день штатного ротируемого журнала.');
        }
        $configured = (string) config('logging.channels.payments.path');
        $directory = realpath(dirname($configured));
        if (! $directory || basename($configured) !== 'payments.log') {
            throw new \DomainException('Не настроен штатный платёжный журнал.');
        }
        $path = $directory.DIRECTORY_SEPARATOR.'payments-'.$day.'.log';
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || ! is_readable($path) || realpath($path) !== $path) {
            throw new \DomainException('Штатный журнал этой даты недоступен.');
        }
        $identity = lstat($path);
        $handle = @fopen($path, 'rb');
        if (! $handle) { throw new \DomainException('Штатный журнал этой даты недоступен.'); }
        try {
            $initial = fstat($handle);
            if (! $initial || ! $identity || $initial['dev'] !== $identity['dev'] || $initial['ino'] !== $identity['ino'] || ($initial['mode'] & 0170000) !== 0100000 || $initial['size'] > self::MAX_BYTES) {
                throw new \DomainException('Превышен допустимый размер файла; данные не изменены.');
            }
            $records = [];
            $prefix = '/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] '.preg_quote(app()->environment(), '/').'\.INFO: '.preg_quote(self::MESSAGE, '/').' (\{[^\r\n]*\})(?: \[\])? *$/Du';
            $bytes = 0;
            while (($raw = fgets($handle, self::MAX_LINE + 1)) !== false) {
                $bytes += strlen($raw);
                if ($bytes > self::MAX_BYTES) {
                    throw new \DomainException('Журнал изменился или превышен лимит; данные не изменены.');
                }
                // Never interpret fragments of a long physical line as separate log entries.
                if (! str_ends_with($raw, "\n")) {
                    while (! feof($handle)) {
                        $fragment = fgets($handle, self::MAX_LINE + 1);
                        if ($fragment === false) { break; }
                        $bytes += strlen($fragment);
                        if ($bytes > self::MAX_BYTES) { throw new \DomainException('Превышен лимит чтения журнала.'); }
                        if (str_ends_with($fragment, "\n")) { break; }
                    }
                    continue;
                }
                $line = rtrim($raw, "\r\n");
                if (! preg_match($prefix, $line, $match) || substr($match[1], 0, 10) !== $day) { continue; }
                try {
                    $context = json_decode($match[2], true, flags: JSON_THROW_ON_ERROR);
                    $observed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $match[1], config('app.timezone'));
                } catch (\Throwable) { continue; }
                if (! $observed || $observed->format('Y-m-d H:i:s') !== $match[1]
                    || ! is_array($context) || count($context) !== 3
                    || ! is_int($context['order_id'] ?? null) || $context['order_id'] < 1
                    || ! is_string($context['refund_id'] ?? null) || ! preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $context['refund_id'])
                    || ! is_string($context['bank_status'] ?? null)) { continue; }
                $status = $context['bank_status'];
                if (! in_array($status, ['COMPLETED','FAILED','DECLINED','CANCELLED'], true)) { continue; }
                $key = $context['order_id'].'|'.$context['refund_id'];
                $records[$key] ??= ['order_id'=>$context['order_id'], 'refund_id'=>$context['refund_id'], 'conflict'=>false, 'negative'=>false];
                if (count($records) > self::MAX_GROUPS) {
                    throw new \DomainException('Превышен лимит групп за день; данные не изменены.');
                }
                if ($status !== 'COMPLETED') {
                    $records[$key]['negative'] = true;
                    $records[$key]['conflict'] = isset($records[$key]['observed_at']);
                    continue;
                }
                if ($records[$key]['negative']) { $records[$key]['conflict'] = true; }
                // Duplicate observations of one confirmed fact do not produce duplicate writes.
                if (! isset($records[$key]['observed_at'])) {
                    $records[$key]['observed_at'] = $observed;
                    $records[$key]['hash'] = hash('sha256', $line);
                }
            }
            $end = fstat($handle);
            clearstatcache(true, $path);
            $currentIdentity = lstat($path);
            if (! $end || ! $currentIdentity || $currentIdentity['dev'] !== $initial['dev'] || $currentIdentity['ino'] !== $initial['ino'] || $end['size'] !== $initial['size'] || $end['mtime'] !== $initial['mtime'] || $bytes !== $initial['size']) {
                throw new \DomainException('Журнал изменился при чтении; данные не изменены.');
            }
            return $records;
        } finally { fclose($handle); }
    }

    private function match(array $record, bool $apply): string
    {
        $order = Order::query()->when($apply, fn ($query) => $query->lockForUpdate())->find($record['order_id']);
        if (! $order) { return 'unmatched'; }
        $matches = PaymentRefund::where('refund_id', $record['refund_id'])
            ->whereHas('payment', fn ($query) => $query->where('payable_type','order')->where('payable_id',$order->id))
            ->limit(2)->get();
        if ($matches->isEmpty()) { return 'unmatched'; }
        // Never guess which payment an external refund identifier referred to.
        if ($matches->count() !== 1) { return 'rejected'; }
        $candidate = $matches->first();
        $payment = $order->payments()->whereKey($candidate->payment_id)->when($apply, fn ($query) => $query->lockForUpdate())->first();
        if (! $payment) { return 'rejected'; }
        $refund = PaymentRefund::where('payment_id',$payment->id)->whereKey($candidate->id)
            ->when($apply, fn ($query) => $query->lockForUpdate())->first();
        if (! $refund || $refund->refund_id !== $record['refund_id'] || $refund->gateway !== 'raiffeisen_ecom'
            || PaymentMethod::whereKey($payment->payment_method_id)->value('gateway') !== 'raiffeisen_ecom'
            || ! $refund->isCompleted() || (float) $refund->amount <= 0
            || $record['observed_at']->lt($refund->created_at)
            || abs($record['observed_at']->diffInSeconds($refund->updated_at)) > 5) {
            return 'rejected';
        }
        if ($refund->isConfirmedForCustomer()) { return 'unchanged'; }
        if (! $apply) { return 'matched'; }
        // Preserve the original bank response and previous local timestamps. No OrderFacts,
        // new event, payment transition, delivery, transport, or external call.
        $refund->timestamps = false;
        $refund->update(['meta' => array_merge($refund->meta ?? [], [
            'customer_refund_confirmation' => [
                'version'=>1, 'source'=>'legacy_raiffeisen_reconcile_log', 'bank_status'=>'COMPLETED',
                'observed_at'=>$record['observed_at']->utc()->toISOString(), 'log_line_sha256'=>$record['hash'],
            ],
        ])]);
        return 'applied';
    }
}
