<?php

namespace App\Services\Catalog\Transfer;

use App\Actions\Inventory\Sync\ApplyOneCStockSnapshotAction;
use App\Models\Product\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class OzonTransfer
{
    public const SOURCE = 'ozon://seller-catalog';

    public static function canWriteCatalog(): bool
    {
        return app()->environment(['local', 'testing']) || config('catalog_transfer.ozon_production_write');
    }

    public function readPage(object $file): void
    {
        $mapping = json_decode($file->mapping, true, 16, JSON_THROW_ON_ERROR);
        $cursor = $mapping['last_id'] ?? '';
        $page = $this->request('/v3/product/list', [
            'filter' => ['visibility' => 'ALL'], 'last_id' => $cursor, 'limit' => 1000,
        ])['result'] ?? [];
        $items = $page['items'] ?? null;
        $next = $page['last_id'] ?? '';
        if (! is_array($items) || ($items && $next !== '' && $next === $cursor)) {
            throw new \RuntimeException('Ozon вернул некорректную страницу каталога.');
        }

        DB::transaction(function () use ($file, $items, $next, $mapping): void {
            $number = $file->cursor;
            foreach ($items as $item) {
                $code = trim((string) ($item['offer_id'] ?? ''));
                $valid = $code !== '' && mb_strlen($code) <= 255 && ! empty($item['product_id']);
                DB::table('catalog_transfer_rows')->insert([
                    'run_id' => $file->run_id, 'file_id' => $file->id, 'row_number' => $number++,
                    'code' => $valid ? $code : null, 'status' => $valid ? 'pending' : 'error',
                    'source' => json_encode([
                        'ozon_product_id' => $item['product_id'] ?? null,
                        'direct_apply' => (bool) ($mapping['direct_apply'] ?? false),
                    ], JSON_THROW_ON_ERROR),
                    'message' => $valid ? null : 'В карточке Ozon отсутствует корректный артикул или ID.',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('catalog_transfer_files')->where('id', $file->id)->update([
                'cursor' => $number, 'total' => $number - 1,
                'mapping' => json_encode([...$mapping, 'last_id' => $next], JSON_THROW_ON_ERROR),
                'status' => $items && $next !== '' ? 'pending' : 'done',
                'updated_at' => now(),
            ]);
        });
    }

    public function process(object $row, bool $apply): array
    {
        if (DB::table('catalog_transfer_rows')->where('run_id', $row->run_id)->where('code', $row->code)->count() > 1) {
            throw new \DomainException('Артикул повторяется в выгрузке Ozon.');
        }
        $product = $this->match($row->code);
        if ($this->protected($product)) {
            return ['skipped', 'Активная карточка или её предложение пропущены.', []];
        }
        $api = app(TransferSources::class)->enrichment($row->code, includeCharacteristics: false);
        $price = $api['price'] ?? null;
        $hasPrice = $api['status'] === 'found' && is_numeric($price) && is_finite((float) $price) && $price > 0;
        $hasStocks = $api['status'] === 'found' && isset($api['stocks']);
        $source = json_decode($row->source, true, 16, JSON_THROW_ON_ERROR);
        $id = (string) $source['ozon_product_id'];
        $info = $this->request('/v3/product/info/list', ['product_id' => [$id]])['items'][0] ?? [];
        if ((string) ($info['offer_id'] ?? '') !== $row->code || (string) ($info['id'] ?? '') !== $id) {
            throw new \RuntimeException('Ozon не подтвердил артикул карточки.');
        }
        $model = $info['model_info'] ?? [];
        $modelId = (string) ($model['model_id'] ?? '');
        $modelCount = (int) ($model['count'] ?? 0);
        $group = ctype_digit($modelId) && $modelId !== '0' && $modelCount > 1
            ? ['ozon_model_id' => $modelId, 'ozon_model_count' => $modelCount]
            : [];
        $preview = json_decode($row->result ?? '{}', true);
        $groupChanged = $apply && empty($source['direct_apply'])
            && $group !== array_intersect_key($preview, array_flip(['ozon_model_id', 'ozon_model_count']));
        if ($groupChanged) {
            $group = [];
        }
        $description = $this->request('/v1/product/info/description', ['product_id' => (int) $id])['result'] ?? [];
        $category = (int) ($info['description_category_id'] ?? 0);
        $type = (int) ($info['type_id'] ?? 0);
        $attributes = $category && $type ? $this->attributes($id, $category, $type) : [];
        $issues = array_values(array_filter([
            $hasPrice ? null : 'Нет подтверждённой цены в 1С',
            $hasStocks ? null : 'Нет подтверждённого снимка остатков 1С',
            $attributes === null ? 'Ozon не разрешил чтение справочника характеристик (HTTP 403)' : null,
            $groupChanged ? 'Состав модели изменился после проверки. Позиция перенесена отдельно.' : null,
        ]));
        $attributes ??= [];
        $taxonId = app(OzonCategoryMapping::class)->categoryId($category.':'.$type);
        $name = trim(strip_tags((string) ($info['name'] ?? '')));
        validator(['name' => $name], ['name' => 'required|string|max:255'])->validate();
        $images = array_values(array_unique(array_filter(
            [...(array) ($info['primary_image'] ?? []), ...(array) ($info['images'] ?? [])],
            'is_string',
        )));
        $result = ['product' => $product?->only(['id', 'name', 'price']), 'proposed_price' => $price,
            'ozon_name' => $name, 'ozon_images' => $images, 'ozon_attributes' => $attributes,
            'ozon_category' => $category.':'.$type, 'taxon_id' => $taxonId ?: null, 'stocks' => $api['stocks'] ?? [],
            'api' => ['status' => $api['status']], 'issues' => $issues, ...$group];
        if (! $apply) {
            return [$product ? 'matched' : 'unmatched', 'Товар будет опубликован после переноса.', $result];
        }

        $saved = DB::transaction(function () use ($row, $name, $price, $description, $images, $api, $attributes, $taxonId, $hasPrice, $hasStocks, $group): bool {
            $product = $this->match($row->code, lock: true);
            if ($this->protected($product, lock: true)) {
                return false;
            }
            $created = $product === null;
            if ($created) {
                $product = new Product;
                $product->state = 'draft';
                $product->sku = $row->code;
                $product->stock = 0;
                $product->backorder = false;
                $product->slug = (Str::slug($name) ?: 'product').'-'.substr(sha1($row->code), 0, 12);
            }
            $product->external_id = $row->code;
            $product->name = $name;
            if (($hasPrice || $created) && ! \App\Actions\Inventory\Sync\RunAutomaticOneCStockRefresh::preservesBasePriceFromImport($product)) {
                $product->price = $hasPrice ? $price : 0;
            }
            if (is_string($description['description'] ?? null) && trim($description['description']) !== '') {
                $product->description = strip_tags($description['description']);
            }
            $product->save();
            $writer = app(TransferProductWriter::class);
            foreach ($attributes as $attribute => $value) {
                $writer->characteristic($product, $attribute, $value);
            }
            if ($taxonId > 0) {
                $product->taxons()->syncWithoutDetaching([$taxonId]);
            }
            if ($hasStocks) {
                app(ApplyOneCStockSnapshotAction::class)->execute($product, $api['stocks']);
            }
            DB::table('catalog_transfer_rows')->where('id', $row->id)->update([
                'applied_product_id' => $product->id, 'product_created' => $created,
                'table_applied_at' => now(), 'api_applied_at' => now(),
                'source' => json_encode([
                    'ozon_product_id' => json_decode($row->source, true)['ozon_product_id'],
                    'images' => $images, 'publish_after_assets' => $group === [], ...$group,
                ], JSON_THROW_ON_ERROR),
            ]);
            $product->flushCache();

            return true;
        }, 3);

        return $saved ? ['applied', 'Карточка и данные 1С сохранены.', $result] : ['skipped', 'Карточка уже активна.', []];
    }

    private function attributes(string $id, int $category, int $type): ?array
    {
        $data = $this->request('/v4/product/info/attributes', [
            'filter' => ['product_id' => [$id], 'visibility' => 'ALL'], 'limit' => 1,
        ])['result'][0] ?? [];
        if ((string) ($data['id'] ?? '') !== $id) {
            throw new \RuntimeException('Ozon не подтвердил товар при чтении характеристик.');
        }
        $labels = Cache::remember('catalog-transfer:ozon-attributes:'.$category.':'.$type, 86400, function () use ($category, $type): ?array {
            $response = $this->request('/v1/description-category/attribute', [
                'description_category_id' => $category, 'type_id' => $type, 'language' => 'RU',
            ], optional: true);

            return $response === null ? null : array_column($response['result'] ?? [], 'name', 'id');
        });
        if ($labels === null) {
            return null;
        }
        $attributes = [];
        foreach ($data['attributes'] ?? [] as $attribute) {
            $label = $labels[$attribute['id']] ?? '';
            $values = array_filter(array_column($attribute['values'] ?? [], 'value'), fn ($value) => is_scalar($value) && trim((string) $value) !== '');
            if ($label !== '' && $values) {
                $attributes[$label] = implode(' / ', array_unique($values));
            }
        }

        return $attributes;
    }

    /** Local seller article lookup only; no request to Ozon. */
    public function match(string $code, bool $lock = false): ?Product
    {
        $query = $this->articleQuery($code)->orderBy('id');

        return $this->resolveArticle($code, ($lock ? $query->lockForUpdate() : $query)->get());
    }

    /**
     * Read-only bulk lookup. Keep the database's exact equality/collation rules
     * per column: PHP grouping of a WHERE IN result would miss aliases which
     * compare equal in MySQL but differ in spelling (case, accents, padding).
     * Each indexed lookup contributes only its identity fields and request
     * index to one bounded SQL round-trip. No state/visibility filter here:
     * even a hidden product can make an otherwise public article ambiguous.
     *
     * @param  list<string>  $codes
     * @return array<string|int, Product|null> Missing and ambiguous codes map to null.
     */
    public function matchManyForRead(array $codes): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($codes)), 100) as $chunk) {
            $union = null;
            foreach ($chunk as $index => $code) {
                $branch = $this->articleQuery($code)->select(['id', 'external_id', 'sku'])
                    ->selectRaw('? AS requested_article_index', [$index]);
                if ($union === null) {
                    $union = $branch;
                } else {
                    $union->unionAll($branch);
                }
            }

            $matches = $union->get()->groupBy('requested_article_index');
            foreach ($chunk as $index => $code) {
                try {
                    $result[$code] = $this->resolveArticle($code, $matches->get($index, collect()));
                } catch (\DomainException) {
                    $result[$code] = null;
                }
            }
        }

        return $result;
    }

    private function articleQuery(string $code): Builder
    {
        return Product::where(fn ($query) => $query->where('external_id', $code)->orWhere('sku', $code));
    }

    private function resolveArticle(string $code, Collection $matches): ?Product
    {
        $product = $matches->first();
        if ($matches->count() > 1 || ($product && filled($product->external_id) && (string) $product->external_id !== $code)) {
            throw new \DomainException('Артикул неоднозначен или у товара указан другой код 1С.');
        }

        return $product;
    }

    public function protected(?Product $product, bool $lock = false): bool
    {
        if ((string) $product?->state === 'active') {
            return true;
        }
        if (! $product?->parent_product_id) {
            return false;
        }
        $parent = Product::whereKey($product->parent_product_id);

        return (string) ($lock ? $parent->lockForUpdate() : $parent)->value('state') === 'active';
    }

    public static function requirePriceForPurchase(Product $product): void
    {
        if ((float) $product->getRawOriginal('price') <= 0
            && DB::table('catalog_transfer_rows')->where('applied_product_id', $product->id)
                ->whereNotNull('source->ozon_product_id')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'items' => 'Цена товара «'.$product->name.'» уточняется.',
            ]);
        }
    }

    /** Read-only seller-owned catalogue endpoints for the empty-description preview. */
    public function descriptionCatalogPage(string $cursor): array
    {
        return $this->request('/v3/product/list', [
            'filter' => ['visibility' => 'ALL'], 'last_id' => $cursor, 'limit' => 1000,
        ], maxBytes: 5_000_000);
    }

    public function descriptionProductInfo(array $ids): array
    {
        return $this->request('/v3/product/info/list', ['product_id' => $ids], maxBytes: 5_000_000);
    }

    public function descriptionByProductId(string $id): array
    {
        return $this->request('/v1/product/info/description', ['product_id' => (int) $id], maxBytes: 512_000);
    }

    private function request(string $path, array $data, bool $optional = false, ?int $maxBytes = null): ?array
    {
        ['client_id' => $client, 'api_key' => $key] = app(TransferApiSettings::class)->ozon();
        if ($client === '' || $key === '') {
            throw new \RuntimeException('Настройте Client ID и API-ключ Ozon на сервере.');
        }
        try {
            $response = Http::acceptJson()->withHeaders(['Client-Id' => $client, 'Api-Key' => $key])
                ->withoutRedirecting()->connectTimeout(5)->timeout(20)
                ->when($maxBytes !== null, fn ($request) => $request->withOptions([
                    'on_headers' => static function ($response) use ($maxBytes): void {
                        if ((int) $response->getHeaderLine('Content-Length') > $maxBytes) {
                            throw new \RuntimeException('Ответ Ozon превышает допустимый объём.');
                        }
                    },
                    'progress' => static function ($total, $downloaded) use ($maxBytes): void {
                        if ($total > $maxBytes || $downloaded > $maxBytes) {
                            throw new \RuntimeException('Ответ Ozon превышает допустимый объём.');
                        }
                    },
                ]))->post('https://api-seller.ozon.ru'.$path, $data);
            if ($maxBytes !== null && strlen($response->body()) > $maxBytes) {
                throw new \RuntimeException('Ответ Ozon превышает допустимый объём.');
            }
        } catch (ConnectionException) {
            throw new TransferRetry(15);
        }
        if ($response->tooManyRequests() || $response->serverError()) {
            throw new TransferRetry(max(5, (int) $response->header('Retry-After')));
        }
        if ($optional && $response->forbidden()) {
            return null;
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new \RuntimeException('Ошибка Ozon API '.$path.', HTTP '.$response->status().'.');
        }

        return $response->json();
    }
}
