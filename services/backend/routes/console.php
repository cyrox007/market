<?php

use App\Services\Integration\OneCOrdersAccessTokens;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

if (config('registration.enabled')) {
    Schedule::command('queue:work', ['redis', '--queue=registration-mail', '--sleep=1', '--tries=3', '--max-time=50', '--timeout=25', '--memory=128'])
        ->everyMinute()->withoutOverlapping(2)->runInBackground();
}

// The local bank sandbox advances orders, but never schedules real integrations or bank refunds.
if (config('local_sber.enabled')) {
    app(\App\Services\Payment\LocalSberSimulator::class)->assertEnabled();
    Schedule::command('payments:reconcile-sberbank')->everyMinute()->withoutOverlapping(10);
    Schedule::command('orders:advance-cooling')->everyMinute()->withoutOverlapping(5);
    Schedule::command('orders:cancel-expired-unpaid')->everyMinute()->withoutOverlapping(10);
    return;
}

if (config('telegram.enabled')) {
    Schedule::call(fn () => app(\App\Services\Telegram\ReplyDelivery::class)->recover())
        ->name('telegram:recover')->everyMinute()->withoutOverlapping(5);
}
Artisan::command('telegram:status', function () {
    // Operator-only aggregate diagnostics; no chat identifiers, tokens or message contents.
    $this->line('enabled: '.(config('telegram.enabled') ? 'yes' : 'no'));
    $this->line('new_orders_configured: '.(config('telegram.checkout_enabled') === true ? 'yes' : 'no'));
    $this->line('legal_reference_valid: '.(app(\App\Services\Telegram\TelegramLegalTerms::class)->current() !== null ? 'yes' : 'no'));
    $configured = false;
    $profile = app()->environment('production') ? 'production' : 'test';
    try { \App\Services\Telegram\BotProfile::fromConfig($profile); $configured = true; } catch (\LogicException) {}
    $this->line('profile_configuration_valid: '.($configured ? 'yes' : 'no'));
    $this->line('new_orders_gate: '.($configured && app(\App\Services\Telegram\TelegramLegalTerms::class)->current() !== null ? 'open' : 'closed'));
    $this->line('orders_created_24h: '.\App\Models\Order\Order::query()->where('source', 'telegram')->where('created_at', '>=', now()->subDay())->count());
    $this->line('active_checkout_drafts: '.\App\Models\TelegramDialogue::query()->where('checkout_expires_at', '>', now())->count());
    $this->line('pending_due: '.\App\Models\TelegramReply::query()->where('state', 'pending')->where('available_at', '<=', now())->count());
    $this->line('expired_leases: '.\App\Models\TelegramReply::query()->where('state', 'sending')->where('lease_until', '<=', now())->count());
    foreach (['pending', 'sending', 'sent', 'failed', 'unknown', 'skipped'] as $state) {
        $this->line($state.': '.\App\Models\TelegramReply::query()->where('state', $state)->count());
    }
})->purpose('Показать агрегированное состояние очереди Telegram без персональных данных');
Schedule::call(fn () => app(\App\Services\Telegram\ReplyDelivery::class)->prune())
    ->name('telegram:prune')->hourly()->withoutOverlapping(10);

if (config('customer_notifications.recovery_enabled')) {
    Schedule::call(fn () => app(\App\Services\CustomerNotifications\Deliveries::class)->recover())
        ->name('customer-notifications:recover')->everyMinute()->withoutOverlapping(10);
}

Schedule::call(fn () => app(\App\Services\CustomerNotifications\WebPush\PushChannel::class)->pruneExpired())
    ->name('customer-notifications:prune-push')->everyMinute()->withoutOverlapping(10);

Schedule::call(fn () => app(\App\Services\StaffNotifications\WebPush\StaffPushDevices::class)->prune())
    ->name('staff-notifications:prune-push')->everyMinute()->withoutOverlapping(10);

if (config('staff_notifications.recovery_enabled')) {
    Schedule::command('staff-notifications:recover', ['--scheduled'])->everyMinute()->withoutOverlapping(10)->runInBackground();
}

Schedule::call(function (): void {
    \App\Models\Payment\FiscalReceipt::query()
        ->where('provider', 'ferma')->whereIn('state', \App\Services\Fiscalization\Fiscalization::mode() === 'off'
            ? ['checking'] : ['queued', 'checking'])
        ->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit(100)->pluck('id')
        ->each(fn ($id) => \App\Jobs\ProcessFiscalReceipt::dispatch($id)->onConnection(config('queue_workers.connection', 'database')));
})->name('fiscalization:dispatch')->everyMinute()->withoutOverlapping(5);

Schedule::call(function (): void {
    if (! \App\Jobs\ReadSberFiscalDocuments::enabled()) {
        return;
    }
    \App\Models\Payment\FiscalReceipt::query()->where('provider', 'sberbank')->where('state', 'external')
        ->where('checks', '<', \App\Jobs\ReadSberFiscalDocuments::MAX_CHECKS)
        ->where('created_at', '<=', now()->subMinutes(6))
        ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
        ->orderBy('next_check_at')->orderBy('id')->limit(10)->pluck('id')
        ->each(fn ($id) => \App\Jobs\ReadSberFiscalDocuments::dispatch($id)->onConnection(config('queue_workers.connection', 'database')));
})->name('fiscalization:sber-status')->everyMinute()->withoutOverlapping(5);

// Bank-managed cash register can exist even if the local issuance mode is off.
// Recent confirmed payments without an intent enter a bounded readback cycle.
Schedule::call(function (): void {
    if (! \App\Jobs\ReadSberFiscalDocuments::enabled()) {
        return;
    }
    \Illuminate\Support\Facades\DB::table('payments')->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
        ->where('payment_methods.gateway', 'sberbank_acquiring')->where('payments.payable_type', 'order')
        ->where('payments.currency', 'RUB')->where('payments.amount_paid', '>', 0)
        ->whereIn('payments.status', ['paid', 'partially_paid', 'refunded', 'partially_refunded'])
        ->whereNotNull('payments.remote_id')
        ->where(fn ($q) => $q->whereNull('payments.fiscal_provider')->orWhere('payments.fiscal_provider', 'sberbank'))
        ->where('payments.updated_at', '<=', now()->subMinutes(6))
        ->where(function ($q): void {
            $q->where(fn ($due) => $due->where('payments.sber_readback_checks', '<', \App\Jobs\ReadSberFiscalDocuments::MAX_CHECKS)
                ->where('payments.sber_readback_next_at', '<=', now()))
                ->orWhere(fn ($recent) => $recent->where('payments.updated_at', '>=', now()->subDay())
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fiscal_receipts')
                        ->whereColumn('fiscal_receipts.payment_id', 'payments.id')->where('provider', 'sberbank')->where('state', 'external'))
                    ->where(fn ($changed) => $changed->whereNull('payments.sber_readback_basis_at')
                        ->orWhereColumn('payments.updated_at', '>', 'payments.sber_readback_basis_at')));
        })->orderBy('payments.sber_readback_next_at')->orderBy('payments.id')->limit(10)->pluck('payments.id')
        ->each(fn ($id) => \App\Jobs\ReadSberFiscalDocuments::dispatch(0, $id)->onConnection(config('queue_workers.connection', 'database')));
})->name('fiscalization:sber-payments-status')->everyMinute()->withoutOverlapping(5);

Schedule::call(function (): void {
    if (! \App\Jobs\ReadFermaFiscalMetadata::enabled()) {
        return;
    }
    \App\Models\Payment\FiscalReceipt::query()->where('provider', 'ferma')->where('state', 'issued')
        ->where('metadata_checks', '<', \App\Jobs\ReadFermaFiscalMetadata::MAX_CHECKS)
        ->where(fn ($q) => $q->whereNull('metadata_next_check_at')->orWhere('metadata_next_check_at', '<=', now()))
        ->where(function ($q): void {
            foreach (\App\Jobs\ReadFermaFiscalMetadata::FIELDS as $field) {
                $q->orWhereNull($field);
            }
        })->orderBy('metadata_next_check_at')->orderBy('id')->limit(10)->pluck('id')
        ->each(fn ($id) => \App\Jobs\ReadFermaFiscalMetadata::dispatch($id)->onConnection(config('queue_workers.connection', 'database')));
})->name('fiscalization:ferma-issued-status')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => app(\App\Services\SupportChat\ModerationRouting::class)->escalateOverdue())
    ->name('support-chat:review-sla')->everyMinute()->withoutOverlapping(10);

Schedule::call(fn () => app(\App\Services\SupportChat\BehaviorObservation::class)->pruneExpired())
    ->name('support-chat:prune-behavior-shadow')->everyMinute()->withoutOverlapping(10);

if (\App\Services\SupportChat\SyntheticExperimentRegistry::enabled()) {
    Schedule::command('queue:work', ['database','--queue=support-experiment','--once','--tries=1','--timeout=15','--memory=128'])
        ->name('support-chat:synthetic-experiment')->everyMinute()->withoutOverlapping(2)->runInBackground();
}

Schedule::call(fn () => app(\App\Services\SupportChat\TrainingDataset::class)->pruneExpired())
    ->name('support-chat:prune-dataset')->everyMinute()->withoutOverlapping(10);

Artisan::command('support-chat:dataset-report', function (): int {
    $report = app(\App\Services\SupportChat\TrainingDataset::class)->report();
    $this->line(json_encode($report, JSON_THROW_ON_ERROR));
    return $report['status'] === 'ok' ? 0 : 1;
})->purpose('Сводные показатели размеченной выборки без содержимого обращений');

Schedule::call(fn () => app(\App\Services\SupportChat\SpamClassifier::class)->purge())
    ->name('support-chat:purge-confirmed-spam')->daily()->withoutOverlapping(10);

Schedule::call(fn () => app(\App\Services\Newsletter\GuestConsent::class)->pruneExpired())
    ->name('newsletter:prune-unconfirmed')->daily()->withoutOverlapping(10);

// AI-04: cleanup remains active even when the pilot is disabled. Generation dispatch is default OFF.
Schedule::call(fn () => app(\App\Services\Interior\RoomPreparations::class)->prune())
    ->name('interior:prune-preparations')->hourly()->withoutOverlapping(10);
if (config('interior_visualization.enabled') === true) {
    Schedule::call(fn () => app(\App\Services\Interior\RoomPreparations::class)->dispatchPending())
        ->name('interior:recover-preparation-dispatch')->everyMinute()->withoutOverlapping(5);
}
if (config('interior_visualization.generation.enabled') === true) {
    Schedule::call(fn () => app(\App\Services\Interior\Generation\RoomGeneration::class)->dispatchPending())
        ->name('interior:dispatch-generation')->everyMinute()->withoutOverlapping(5);
}
Schedule::call(fn () => app(\App\Services\Interior\Generation\DatabaseSubmissionLedger::class)->prune())
    ->name('interior:prune-attempts')->daily()->withoutOverlapping(10);
Schedule::command('audit:prune-activity')->hourly()->withoutOverlapping(10);
Schedule::call(fn () => app(OneCOrdersAccessTokens::class)->pruneRevoked())
    ->name('onec:prune-revoked-access-tokens')->daily()->withoutOverlapping(10);
if (config('activity_audit.enabled')) {
    Schedule::command('audit:check-activity')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();
    Schedule::command('queue:work', [config('queue_workers.connection', 'database'), '--queue=activity-audit', '--sleep=1', '--tries=3', '--max-time=25', '--timeout=30', '--memory=128'])
        ->everyMinute()->withoutOverlapping(2)->runInBackground();
}

// Full catalog-quality and image checks run in the scheduler, never in a web request.
// The bank sandbox deliberately schedules only its own two commands.
Schedule::command('catalog:audit-cards')->dailyAt('03:30')->withoutOverlapping(180);
Schedule::command('catalog:sync-filter-search')->hourly()->withoutOverlapping(30);

Schedule::command('payments:reconcile-sberbank')->everyMinute()->withoutOverlapping(10)->runInBackground();
Schedule::command('orders:recover-integration')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('orders:process-cancellation-refunds')->everyMinute()->withoutOverlapping(10);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (config('cache_segments.warm_schedule', true)) {
    Schedule::command('cache:warm-hot')->everyFiveMinutes()->withoutOverlapping(30)->runInBackground();
}

// Hourly warm-up for warehouse cities (enabled by default; set ADDRESS_DIRECTORY_WARM_SCHEDULE=false to opt out).
// Never warms address hierarchies or substitutes expired data for checkout address verification.
if (config('address_directory.warm_schedule', true)) {
    Schedule::command('address-directory:warm-cache')->hourly()->withoutOverlapping(10);
}

Schedule::command('orders:cancel-expired-unpaid')
    ->everyMinute()
    ->withoutOverlapping(10);

Schedule::command('orders:advance-cooling')->everyMinute()->withoutOverlapping(5);

// Старый минутный импорт каталога сохраняется как legacy.
if (config('catalog_import.config.svetofor_1c.legacy_minute_sync_schedule_enabled', false)) {
    Schedule::command('inventory:sync-1c-minute')
        ->everyMinute()
        ->withoutOverlapping(1);
}

// Independent stock-only bounded task. Does not consume the old integration-1c queue.
if (config('catalog_import.config.svetofor_1c.stock_auto_enabled', false)) {
    Schedule::command('inventory:refresh-1c-stocks-batch')->everyMinute()->withoutOverlapping(15)->runInBackground();
}

// Обработка очередей (default, integration-1c) — короткий запуск раз в минуту через cron + schedule:run
// connection — позиционный аргумент queue:work (не --connection, см. artisan queue:work --help)
Schedule::command('queue:work', array_merge(
    [config('queue_workers.connection', 'database')],
    [
        '--queue' => implode(',', config('queue_workers.queues', ['default', 'integration-1c'])),
        '--sleep' => 1,
        '--tries' => (string) config('queue_workers.tries', 3),
        '--max-time' => (string) config('queue_workers.max_time', 55),
        '--memory' => (string) config('queue_workers.memory', 256),
        '--timeout' => (string) config('queue_workers.timeout', 120),
    ]
))
    ->everyMinute()
    ->withoutOverlapping((int) config('queue_workers.max_time', 55))
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/queue-worker.log'));


// A controlled one-payment readback for legacy orders without a fiscal intent.
// Does not create a receipt or a payment, and never scans old orders.
\Illuminate\Support\Facades\Artisan::command('fiscalization:read-sber-status {payment_id}', function (): int {
    $paymentId = filter_var($this->argument('payment_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (! $paymentId || ! \App\Jobs\ReadSberFiscalDocuments::enabled()) {
        $this->error('Укажите ID платежа и проверьте разрешённую настройку чтения статусов Сбера.');
        return 1;
    }
    $queued = \Illuminate\Support\Facades\DB::transaction(function () use ($paymentId): bool {
        $payment = \Vanilo\Payment\Models\PaymentProxy::query()->with('method')->whereKey($paymentId)->lockForUpdate()->first();
        if (! $payment || $payment->payable_type !== 'order' || $payment->method?->gateway !== 'sberbank_acquiring'
            || $payment->fiscal_provider === 'ferma' || $payment->currency !== 'RUB' || (float) $payment->amount_paid <= 0
            || ! in_array($payment->getRawOriginal('status'), ['paid', 'partially_paid', 'refunded', 'partially_refunded'], true)
            || ! \Illuminate\Support\Str::isUuid((string) $payment->remote_id)
            || \App\Services\Payment\LocalSberSimulator::isSimulatedId((string) $payment->remote_id)
            || ! $payment->updated_at || $payment->updated_at->gt(now()->subMinutes(6))) {
            return false;
        }
        if (! $payment->sber_readback_next_at || (int) $payment->sber_readback_checks >= \App\Jobs\ReadSberFiscalDocuments::MAX_CHECKS) {
            \Illuminate\Support\Facades\DB::table('payments')->where('id', $payment->id)->update([
                'sber_readback_checks' => 0, 'sber_readback_next_at' => now(), 'sber_readback_basis_at' => $payment->updated_at,
            ]);
        }
        return true;
    });
    if (! $queued) {
        $this->error('Нет подходящего подтверждённого платежа Сбера для чтения.');
        return 1;
    }
    \App\Jobs\ReadSberFiscalDocuments::dispatch(0, $paymentId)->onConnection(config('queue_workers.connection', 'database'));
    $this->info('Проверка одного платежа поставлена в очередь. Это не подтверждение наличия чека.');
    return 0;
})->purpose('Прочитать статусы чеков одного известного платежа Сбера без их формирования');


\Illuminate\Support\Facades\Artisan::command('fiscalization:read-ferma-status {receipt_id}', function (): int {
    $id = filter_var($this->argument('receipt_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (! $id || ! \App\Jobs\ReadFermaFiscalMetadata::enabled()) {
        return 1;
    }
    $queued = \Illuminate\Support\Facades\DB::transaction(function () use ($id): bool {
        $record = \App\Models\Payment\FiscalReceipt::query()->whereKey($id)->lockForUpdate()->first();
        if (! $record || $record->provider !== 'ferma' || $record->state !== 'issued') {
            return false;
        }
        if ($record->metadata_checks >= \App\Jobs\ReadFermaFiscalMetadata::MAX_CHECKS) {
            \Illuminate\Support\Facades\DB::table('fiscal_receipts')->where('id', $record->id)->update([
                'metadata_checks' => 0, 'metadata_next_check_at' => now(),
            ]);
        }
        return true;
    });
    if (! $queued) {
        $this->error('Нет сформированного чека Ferma.');
        return 1;
    }
    \App\Jobs\ReadFermaFiscalMetadata::dispatch($id)->onConnection(config('queue_workers.connection', 'database'));
    $this->info('Поставлено чтение уже сформированного чека. Новый чек не формируется.');
    return 0;
})->purpose('Уточнить недостающие реквизиты одного сформированного чека Ferma');


// An explicit, date-only acquiring lookup, including locally Ferma-fiscalized
// Sber payments. No cash-register request or queued fiscal readback.
Artisan::command('fiscalization:read-sber-payment-date {order_id} {payment_id}', function (): int {
    $options = ['options' => ['min_range' => 1]];
    $orderId = filter_var($this->argument('order_id'), FILTER_VALIDATE_INT, $options);
    $paymentId = filter_var($this->argument('payment_id'), FILTER_VALIDATE_INT, $options);
    if (! $orderId || ! $paymentId) {
        $this->error('Укажите точные ID заказа и платежа.');
        return 1;
    }
    $status = app(\App\Services\Payment\SberPaymentDateReadback::class)->read($orderId, $paymentId);
    $this->line(json_encode(['order_id' => $orderId, 'payment_id' => $paymentId, 'result' => $status], JSON_THROW_ON_ERROR));

    return in_array($status, ['stored', 'already_known'], true) ? 0 : 1;
})->purpose('Прочитать только банковскую дату одного подтверждённого платежа Сбера без фискальных запросов');
