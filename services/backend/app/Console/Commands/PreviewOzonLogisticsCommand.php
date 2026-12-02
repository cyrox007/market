<?php

namespace App\Console\Commands;

use App\Models\Inventory\Warehouse;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\IOFactory;

class PreviewOzonLogisticsCommand extends Command
{
    protected $signature = 'shipping:preview-ozon {file : XLSX-отчёт по настройкам логистики}';
    protected $description = 'Разобрать отчёт Ozon в черновой план без изменения БД';

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path) || filesize($path) > 20 * 1024 * 1024) {
            $this->error('Укажите существующий XLSX-файл размером до 20 МБ.');

            return self::FAILURE;
        }
        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
            $priorities = $book->getSheetByName('Приоритеты складов');
            $enabled = $book->getSheetByName('Доставляю');
            $disabled = $book->getSheetByName('Не доставляю');
            if (! $priorities || ! $enabled || $enabled->getCell('A2')->getValue() !== 'Склад'
                || $priorities->getCell('B2')->getValue() !== 'Склад 1') {
                $this->error('Структура отчёта отличается от поддерживаемого формата Ozon.');

                return self::FAILURE;
            }
            $warehouses = Warehouse::query()->get(['id', 'name', 'external_id']);
            $resolve = static function (string $name) use ($warehouses): ?int {
                $matches = $warehouses->filter(fn ($row) => $row->name === $name || $row->external_id === $name);

                return $matches->count() === 1 ? (int) $matches->first()->id : null;
            };
            $plan = ['status' => 'draft', 'activation_allowed' => false, 'warehouse_priorities' => [], 'directions' => [], 'disabled' => [], 'unmapped_warehouses' => []];
            $unknown = [];
            foreach ($priorities->toArray(null, false, false) as $index => $row) {
                if ($index < 3 || blank($row[0] ?? null)) {
                    continue;
                }
                $sources = [];
                for ($i = 1; $i < count($row); $i += 2) {
                    if (blank($row[$i] ?? null)) {
                        continue;
                    }
                    $name = trim((string) $row[$i]);
                    $id = $resolve($name);
                    if ($id === null) {
                        $unknown[$name] = true;
                    }
                    $sources[] = ['warehouse_name' => $name, 'warehouse_id' => $id, 'priority' => $row[$i + 1] ?? null];
                }
                $plan['warehouse_priorities'][] = ['territory' => $row[0], 'sources' => $sources];
            }
            foreach ($enabled->toArray(null, false, false) as $index => $row) {
                if ($index < 3 || blank($row[0] ?? null)) {
                    continue;
                }
                $name = trim((string) $row[0]);
                $id = $resolve($name);
                if ($id === null) {
                    $unknown[$name] = true;
                }
                $plan['directions'][] = [
                    'warehouse_name' => $name, 'warehouse_id' => $id, 'method' => $row[2] ?? null,
                    'method_type' => $row[3] ?? null, 'country' => $row[4] ?? null,
                    'region' => $row[6] ?? null, 'city' => $row[7] ?? null,
                    'delivery_status' => $row[8] ?? null, 'days_min' => $row[9] ?? null, 'days_max' => $row[10] ?? null,
                    'tariff_type' => $row[11] ?? null, 'price' => $row[12] ?? null,
                    'minimum_weight' => $row[13] ?? null, 'minimum_weight_price' => $row[14] ?? null,
                    'requires_approval' => true,
                ];
            }
            if ($disabled) {
                foreach ($disabled->toArray(null, false, false) as $index => $row) {
                    if ($index >= 2 && filled($row[0] ?? null)) {
                        $plan['disabled'][] = array_slice($row, 0, 6);
                    }
                }
            }
            $plan['unmapped_warehouses'] = array_keys($unknown);
            $this->line(json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $book->disconnectWorksheets();

            return self::SUCCESS;
        } catch (\Throwable $error) {
            report($error);
            $this->error('Не удалось прочитать отчёт Ozon.');

            return self::FAILURE;
        }
    }
}
