<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Catalog\Transfer\EmptyDescriptionFill;
use App\Services\Catalog\Transfer\EmptyDescriptionFillRejected;
use Illuminate\Console\Command;

final class FillEmptyProductDescriptions extends Command
{
    protected $signature = 'catalog:fill-empty-descriptions
        {--plan= : Private plan filename (letters, digits, hyphens)}
        {--source=all : history, ozon or all}
        {--max-items=50 : Maximum rows staged per preview (1–100)}
        {--max-pages=20 : Maximum seller catalogue pages (1–100)}
        {--apply= : SHA256 of the exact reviewed private plan}';

    protected $description = 'Preview or explicitly apply own-source descriptions to existing empty sellable cards only';

    public function handle(EmptyDescriptionFill $fill): int
    {
        $name = (string) $this->option('plan');
        $source = (string) $this->option('source');
        $limit = filter_var($this->option('max-items'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $pages = filter_var($this->option('max-pages'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $confirmed = (string) $this->option('apply');
        if (! preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $name) || ! in_array($source, ['history', 'ozon', 'all'], true)
            || $limit === false || $pages === false || ($confirmed !== '' && ! preg_match('/\A[0-9a-f]{64}\z/', $confirmed))) {
            $this->error('Укажите имя плана, корректные лимиты и, для записи, точный SHA256.');

            return self::FAILURE;
        }
        $directory = storage_path('app/private/catalog-description-plans');
        $path = $directory.'/'.$name.'.json';
        try {
            if (is_link($directory) || is_link($path)) {
                throw new EmptyDescriptionFillRejected('Недопустимый путь плана.');
            }
            if ($confirmed !== '') {
                if (! is_file($path) || (fileperms($path) & 0077) !== 0 || filesize($path) > 12_000_000) {
                    throw new EmptyDescriptionFillRejected('План отсутствует или не защищён.');
                }
                $bytes = file_get_contents($path);
                if (! is_string($bytes) || ! hash_equals($confirmed, hash('sha256', $bytes))) {
                    throw new EmptyDescriptionFillRejected('SHA256 не совпадает; ничего не изменено.');
                }
                $plan = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
                if (! is_array($plan) || ($plan['version'] ?? null) !== 1 || ! is_int($plan['created_at'] ?? null)
                    || $plan['created_at'] < time() - 86400 || $plan['created_at'] > time()) {
                    throw new EmptyDescriptionFillRejected('План просрочен или имеет неизвестную версию.');
                }
                $this->info('Применено описаний: '.$fill->apply($plan));

                return self::SUCCESS;
            }

            if (file_exists($path)) {
                throw new EmptyDescriptionFillRejected('План уже существует. Используйте новое имя.');
            }
            $preview = $fill->preview($source, $limit, $pages);
            $plan = ['version' => 1, 'created_at' => time(), ...$preview];
            $bytes = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (strlen($bytes) > 12_000_000) {
                throw new EmptyDescriptionFillRejected('План превышает допустимый объём.');
            }
            $mask = umask(0077);
            try {
                if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    throw new EmptyDescriptionFillRejected('Не удалось создать закрытый каталог.');
                }
                if ((fileperms($directory) & 0077) !== 0) {
                    throw new EmptyDescriptionFillRejected('Закрытый каталог имеет лишние права доступа.');
                }
                $file = fopen($path, 'xb');
                if ($file === false) {
                    throw new EmptyDescriptionFillRejected('Не удалось создать новый план.');
                }
                $complete = false;
                try {
                    if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file)) {
                        throw new EmptyDescriptionFillRejected('Не удалось записать полный план.');
                    }
                    $complete = true;
                } finally {
                    fclose($file);
                    if (! $complete) {
                        @unlink($path);
                    }
                }
            } finally {
                umask($mask);
            }

            $this->line(json_encode($preview['stats'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $this->table(['Market ID', 'Код', 'Источник', 'ID источника', 'SHA256 текста'], array_map(
                fn ($row) => [$row['id'], $row['code'], $row['source'], $row['source_id'], $row['source_hash']], $preview['rows']
            ));
            $this->info('План: '.$name.' · SHA256: '.hash('sha256', $bytes));
            $this->line('Описание не изменено. План закрытый, действителен 24 часа; проверьте перед применением.');

            return self::SUCCESS;
        } catch (\Throwable $error) {
            // No HTTP response body, token or source text in command output.
            $this->error($error instanceof EmptyDescriptionFillRejected
                ? $error->getMessage()
                : 'Операция остановлена: '.class_basename($error));
            if ($error instanceof \RuntimeException && preg_match('~\AОшибка Ozon API /v[13]/product/(?:list|info/list|info/description), HTTP [0-9]{3}\.\z~', $error->getMessage())) {
                $this->line($error->getMessage());
            }

            return self::FAILURE;
        }
    }
}
