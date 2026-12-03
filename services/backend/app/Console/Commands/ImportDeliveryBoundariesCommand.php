<?php

namespace App\Console\Commands;

use App\Services\Shipping\DeliveryBoundaryDirectory;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ImportDeliveryBoundariesCommand extends Command
{
    protected $signature = 'shipping:import-boundaries {file} {--region=} {--source=} {--date=} {--apply : Заменить снимок границ региона}';
    protected $description = 'Проверить и при явном --apply загрузить сопоставленные границы GeoJSON для карты доставки';

    public function handle(DeliveryBoundaryDirectory $directory): int
    {
        $file = (string) $this->argument('file');
        if (! is_file($file) || ! is_readable($file) || filesize($file) > 8 * 1024 * 1024) {
            $this->error('Укажите GeoJSON-файл размером до 8 МБ.');

            return self::FAILURE;
        }
        try {
            $data = json_decode(file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
            $result = $directory->import((string) $this->option('region'), $data,
                (string) $this->option('source'), (string) $this->option('date'), ! $this->option('apply'));
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (ValidationException $error) {
            $this->error($error->validator->errors()->first());
        } catch (\Throwable $error) {
            report($error);
            $this->error('Границы не импортированы. Проверьте файл, справочник и журнал.');
        }

        return self::FAILURE;
    }
}
