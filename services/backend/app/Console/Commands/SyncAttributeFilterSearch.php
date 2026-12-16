<?php

namespace App\Console\Commands;

use App\Services\Product\AttributeFilterSearch;
use Illuminate\Console\Command;

class SyncAttributeFilterSearch extends Command
{
    protected $signature = 'catalog:sync-filter-search';

    protected $description = 'Пересчитать характеристики со строкой поиска в фильтре по порогу числа значений';

    public function handle(AttributeFilterSearch $filterSearch): int
    {
        $this->info('Изменено характеристик: '.$filterSearch->sync());

        return self::SUCCESS;
    }
}
