<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Inventory\Sync\RunAutomaticOneCStockRefresh;
use Illuminate\Console\Command;

final class InventoryRefresh1CStocksBatchCommand extends Command
{
    protected $signature = 'inventory:refresh-1c-stocks-batch {--dry-run} {--initial-pass} {--after-id=0} {--max-batches=} {--priority-only} {--prioritize-changed-after=}';
    protected $description = 'Ограниченное автоматическое обновление остатков существующих товаров из 1С';

    public function handle(RunAutomaticOneCStockRefresh $refresh): int
    {
        if ($this->option('dry-run') || $this->option('initial-pass') || $this->option('prioritize-changed-after')) {
            if (! \Illuminate\Support\Facades\Schema::hasColumn('onec_stock_refresh_states', 'last_price_result')) {
                $this->error('Требуется миграция пакетной синхронизации.');
                return self::FAILURE;
            }
            try {
                $max = $this->option('max-batches') === null ? null : max(1,min(20,(int)$this->option('max-batches')));
                $cursor = max(0,(int)$this->option('after-id'));
                $priority = (bool)$this->option('priority-only');
                if ($changedAfter = $this->option('prioritize-changed-after')) {
                    $stats = $refresh->prioritizeChanged((string)$changedAfter,(bool)$this->option('dry-run'));
                } elseif ($this->option('dry-run')) {
                    $stats = $refresh->preview($cursor,$max,$priority);
                } else {
                    $stats = $refresh->initialPass($cursor,$max,$priority);
                }
                $this->line(json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            } catch (\RuntimeException) {
                $this->error('Проверьте конфигурацию пакетного HTTPS API и отсутствие параллельной синхронизации.');
                return self::FAILURE;
            }
        }
        if (! $refresh::enabled()) {
            $this->info('Автоматическое обновление остатков выключено.');
            return self::SUCCESS;
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('onec_stock_refresh_states')) {
            $this->error('Требуется миграция состояния автоматического обновления остатков.');
            return self::FAILURE;
        }
        if (($refresh::bulkEnabled() || $refresh::priceEnabled()) && ! \Illuminate\Support\Facades\Schema::hasColumn('onec_stock_refresh_states', 'last_price_result')) {
            $this->error('Требуется миграция пакетной синхронизации.');
            return self::FAILURE;
        }
        if (! $refresh::configurationReady()) {
            $this->error('Автоматическое обновление требует HTTPS API и общего межпроцессного cache store для блокировок.');
            return self::FAILURE;
        }
        $stats = $refresh->execute();
        $this->info(sprintf('Попыток: %d; успешно: %d; требуют повтора: %d.', $stats['attempted'], $stats['success'], $stats['failed']));
        if ($refresh::bulkEnabled()) {
            $this->line(json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        return self::SUCCESS;
    }
}
