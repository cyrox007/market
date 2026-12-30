<?php

namespace App\Console\Commands;

use App\Services\Catalog\Transfer\OzonRatingSnapshotImport;
use Illuminate\Console\Command;

final class ImportOzonRatingSnapshot extends Command
{
    protected $signature = 'catalog:import-ozon-rating-snapshot {csv : Private local aggregate CSV} {--commit= : SHA256 of exact reviewed snapshot}';

    protected $description = 'Preview or commit an exact offline full Ozon ratings snapshot';

    public function handle(OzonRatingSnapshotImport $import): int
    {
        $path = (string) $this->argument('csv');
        $confirmed = (string) $this->option('commit');
        if (! is_file($path) || is_link($path) || filesize($path) > 2_000_000) {
            $this->error('Недопустимый локальный CSV.');
            return self::FAILURE;
        }
        $bytes = file_get_contents($path, length: 2_000_001);
        if (! is_string($bytes) || ($confirmed !== '' && ! hash_equals(hash('sha256', $bytes), $confirmed))) {
            $this->error('SHA256 не совпадает, запись отменена.');
            return self::FAILURE;
        }
        try {
            $result = $import->run($bytes, $confirmed !== '');
        } catch (\DomainException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return self::SUCCESS;
    }
}
