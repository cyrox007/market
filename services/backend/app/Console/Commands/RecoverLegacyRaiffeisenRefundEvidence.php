<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payment\LegacyRaiffeisenRefundEvidence;
use Illuminate\Console\Command;

/** No scheduler, network, automatic deployment action or historical mail replay. */
final class RecoverLegacyRaiffeisenRefundEvidence extends Command
{
    protected $signature = 'payments:recover-raiffeisen-refund-evidence {date : Завершённый день YYYY-MM-DD} {--apply : Сохранить только подтверждённое историческое происхождение}';
    protected $description = 'Проверить штатный локальный журнал сверки старых возвратов, без обращения к банку';

    public function handle(LegacyRaiffeisenRefundEvidence $evidence): int
    {
        try {
            $counts = $evidence->recover((string) $this->argument('date'), (bool) $this->option('apply'));
        } catch (\DomainException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        } catch (\Throwable) {
            // Do not emit exceptions, query bindings, bank data, filenames or context.
            $this->error('Проверка прервана. Если был выбран --apply, предыдущие отдельные метки могли сохраниться; повторите сухую проверку.');
            return self::FAILURE;
        }
        $this->line(json_encode(['mode'=>$this->option('apply')?'apply':'dry-run', ...$counts], JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
