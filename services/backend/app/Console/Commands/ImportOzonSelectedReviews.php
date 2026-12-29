<?php

namespace App\Console\Commands;

use App\Services\Catalog\Transfer\OzonSelectedReviewImport;
use Illuminate\Console\Command;

final class ImportOzonSelectedReviews extends Command
{
    protected $signature = 'catalog:import-ozon-selected-reviews {csv : Private local seller export} {--commit= : SHA256 of exact reviewed CSV; creates pending records only}';

    protected $description = 'Preview a seller-owned Ozon five-star CSV selection, or import it for moderation';

    public function handle(OzonSelectedReviewImport $import): int
    {
        $path = (string) $this->argument('csv');
        $confirmed = (string) $this->option('commit');
        if (! is_file($path) || is_link($path) || filesize($path) > 16_000_000) {
            $this->error('Недопустимый локальный CSV.');

            return self::FAILURE;
        }
        $bytes = file_get_contents($path, length: 16_000_001);
        if (! is_string($bytes)) {
            return self::FAILURE;
        }
        $hash = hash('sha256', $bytes);
        if ($confirmed !== '' && ! hash_equals($hash, $confirmed)) {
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
        $this->info(($confirmed === '' ? 'Предпросмотр без записи' : 'Созданы записи на модерации').' SHA256: '.$hash);

        return self::SUCCESS;
    }
}
