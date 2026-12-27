<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Inventory\Sync\RunAutomaticOneCStockRefresh;
use Illuminate\Console\Command;

final class InventoryRefresh1CStocksBatchCommand extends Command
{
    protected $signature = 'inventory:refresh-1c-stocks-batch';
    protected $description = 'Ограниченное автоматическое обновление остатков существующих товаров из 1С';

    public function handle(RunAutomaticOneCStockRefresh $refresh): int
    {
        if (! $refresh::enabled()) {
            $this->info('Автоматическое обновление остатков выключено.');
            return self::SUCCESS;
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('onec_stock_refresh_states')) {
            $this->error('Требуется миграция состояния автоматического обновления остатков.');
            return self::FAILURE;
        }
        if (! $refresh::configurationReady()) {
            $this->error('Автоматическое обновление требует HTTPS API и общего межпроцессного cache store для блокировок.');
            return self::FAILURE;
        }
        $stats = $refresh->execute();
        $this->info(sprintf('Попыток: %d; успешно: %d; требуют повтора: %d.', $stats['attempted'], $stats['success'], $stats['failed']));
        return self::SUCCESS;
    }
}
