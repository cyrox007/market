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
    \App\Jobs\ReadSberFiscalDocuments::dispatch(0, $paymentId)->onConnection(config('queue_workers.connection', 'database'));
    $this->info('Проверка одного платежа поставлена в очередь. Это не подтверждение наличия чека.');
    return 0;
})->purpose('Прочитать статусы чеков одного известного платежа Сбера без их формирования');
