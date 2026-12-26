<?php
namespace App\Services\Telegram;

use App\Actions\Cart\Exceptions\CartProductUnavailableException;
use App\Models\Shipping\ShippingLocation;
use App\Models\TelegramDialogue;
use Illuminate\Validation\ValidationException;

/** Server-side screen descriptions: no user-supplied identifiers are accepted as actions. */
final class CatalogDialogue
{
    public function __construct(private TelegramCatalog $catalog, private TelegramCart $cart) {}

    public function command(TelegramDialogue $dialogue, string $command, ?string $query = null): array
    {
        return $this->withOwner($dialogue, function () use ($dialogue, $command, $query): array {
            return match ($command) {
                '/catalog' => $this->categories($dialogue, 1, null),
                '/search' => $this->searchPrompt($dialogue),
                '/region' => $this->regions($dialogue, 1),
                '/cart' => $this->cartScreen($dialogue),
                'query' => $this->searchResults($dialogue, $query),
                'quantity' => $this->quantityInput($dialogue, $query),
            };
        });
    }

    public function action(TelegramDialogue $dialogue, string $action, array $args): array
    {
        return $this->withOwner($dialogue, function () use ($dialogue, $action, $args): array {
            $page = (int) ($args['page'] ?? 1);
            $id = (int) ($args['id'] ?? 0);
            return match ($action) {
                'categories' => $this->categories($dialogue, $page, $id ?: null),
                'regions' => $this->regions($dialogue, $page),
                'region' => $this->chooseRegion($dialogue, $id),
                'category' => $this->products($dialogue, 1, $id, null),
                'products' => $this->products($dialogue, $page, $dialogue->context['category'] ?? null, $dialogue->context['query'] ?? null),
                'card' => $this->card($dialogue, $id),
                'variants' => $this->variants($dialogue, $id, $page),
                'add' => $this->add($dialogue, $id, $args['price'] ?? null),
                'search' => $this->searchPrompt($dialogue),
                'cart' => $this->cartScreen($dialogue),
                'manage_cart' => $this->manageCart($dialogue, $page),
                'manage_item' => $this->manageItem($dialogue, $id, $page),
                default => $this->screen('Кнопка устарела. Используйте /catalog.', []),
            };
        });
    }

    private function withOwner(TelegramDialogue $dialogue, callable $call): mixed
    {
        $attrs = request()->attributes;
        $had = $attrs->has('cart_reservation_owner'); $old = $attrs->get('cart_reservation_owner');
        $attrs->set('cart_reservation_owner', $dialogue->reservation_owner);
        try { return $call(); }
        finally { if ($had) { $attrs->set('cart_reservation_owner', $old); } else { $attrs->remove('cart_reservation_owner'); } }
    }

    private function region(TelegramDialogue $dialogue): ?int
    {
        if ($dialogue->region_id && ! ShippingLocation::query()->whereKey($dialogue->region_id)->where('type', 'region')->where('is_active', true)->exists()) {
            $this->cart->release($dialogue); $dialogue->region_id = null;
        }
        return $dialogue->region_id;
    }

    private function categories(TelegramDialogue $d, int $page, ?int $parent): array
    {
        $d->stage = 'catalog'; $d->context = null;
        $data = $this->catalog->categories($page, $parent);
        return $this->listing('Категории товаров', $data, 'category', 'categories', $parent, [['Поиск', 'search', []], ['Регион', 'regions', []], ['Корзина', 'cart', []]]);
    }

    private function regions(TelegramDialogue $d, int $page): array
    {
        $d->stage = 'catalog';
        return $this->listing('Выберите регион для цены и наличия', $this->catalog->regions($page), 'region', 'regions', null, [['Каталог', 'categories', []]]);
    }

    private function chooseRegion(TelegramDialogue $d, int $id): array
    {
        $region = ShippingLocation::query()->whereKey($id)->where('is_active', true)->where('type', 'region')->first();
        if (! $region) { return $this->regions($d, 1); }
        if ($d->region_id !== $id) { $this->cart->release($d); $d->region_id = $id; }
        $d->stage = 'catalog';
        return $this->screen('Регион: '.$this->text($region->name, 100).'. Цена и наличие будут уточняться по региону.', [['Каталог', 'categories', []], ['Поиск', 'search', []], ['Корзина', 'cart', []]]);
    }

    private function searchPrompt(TelegramDialogue $d): array
    {
        $d->stage = 'search'; $d->context = null;
        return $this->screen('Введите название товара, артикул или код (до 80 символов).', [['Каталог', 'categories', []]]);
    }

    private function searchResults(TelegramDialogue $d, ?string $query): array
    {
        if ($query === null || mb_strlen($query) < 2 || mb_strlen($query) > 80 || str_contains($query, '%') || ! preg_match('/[\p{L}\p{N}]/u', $query) || count(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: []) > 8) { return $this->searchPrompt($d); }
        return $this->products($d, 1, null, $query);
    }

    private function manageCart(TelegramDialogue $d, int $page): array
    {
        $d->stage = 'catalog';
        $data = $this->cart->lines($d, $page); $buttons = [];
        foreach ($data['items'] as $item) { $buttons[] = [$this->text($item['name'], 55).' × '.$item['quantity'], 'manage_item', ['id' => $item['id'], 'page' => $data['page']]]; }
        if ($data['page'] > 1) { $buttons[] = ['← Назад', 'manage_cart', ['page' => $data['page'] - 1]]; }
        if ($data['has_more']) { $buttons[] = ['Далее →', 'manage_cart', ['page' => $data['page'] + 1]]; }
        $buttons[] = ['Корзина', 'cart', []];
        return $this->screen($data['items'] ? 'Выберите позицию для изменения количества.' : 'Корзина пуста.', $buttons);
    }

    private function manageItem(TelegramDialogue $d, int $itemId, int $page): array
    {
        $items = $this->cart->lines($d, $page)['items'];
        $item = collect($items)->firstWhere('id', $itemId);
        if (! $item) { return $this->manageCart($d, $page); }
        $d->stage = 'cart_quantity'; $d->context = ['cart_item_id' => $itemId, 'page' => $page];
        return $this->screen($this->text($item['name'], 100)."\nСейчас: ".$item['quantity']." шт. Введите новое количество от 0 до 100 (0 удаляет позицию).", [['Назад', 'manage_cart', ['page' => $page]]]);
    }

    private function quantityInput(TelegramDialogue $d, ?string $query): array
    {
        $itemId = (int)($d->context['cart_item_id'] ?? 0); $page = (int)($d->context['page'] ?? 1);
        if (! is_string($query) || ! preg_match('/^(?:0|[1-9][0-9]?|100)$/D', $query)) { return $this->manageItem($d, $itemId, $page); }
        try { $applied = $this->cart->changeQuantity($d, $itemId, (int)$query); }
        catch (ValidationException|CartProductUnavailableException) { return $this->cartScreen($d, 'Количество не изменено: условия недоступны.'); }
        return $this->cartScreen($d, $applied === (int)$query ? 'Количество обновлено.' : 'Количество ограничено доступным остатком или общим лимитом.');
    }

    private function products(TelegramDialogue $d, int $page, ?int $category, ?string $query): array
    {
        $d->stage = 'catalog'; $d->context = ['category' => $category, 'query' => $query, 'page' => $page];
        $data = $this->catalog->products($query, $category, $page, $this->region($d));
        $extra = [['Каталог', 'categories', []], ['Поиск', 'search', []], ['Корзина', 'cart', []]];
        if ($category) { array_unshift($extra, ['Подкатегории', 'categories', ['id' => $category]]); }
        return $this->listing('Товары', $data, 'card', 'products', null, $extra);
    }

    private function variants(TelegramDialogue $d, int $sku, int $page): array
    {
        $d->stage = 'catalog';
        return $this->listing('Варианты товара', $this->catalog->variants($sku, $page, $this->region($d)), 'card', 'variants', $sku, [['Назад', 'products', ['page' => $d->context['page'] ?? 1]], ['Корзина', 'cart', []]]);
    }

    private function card(TelegramDialogue $d, int $id, string $notice = ''): array
    {
        $d->stage = 'catalog'; $region = $this->region($d);
        $card = $this->catalog->card($id, $region);
        if (! $card) { return $this->screen('Товар больше недоступен.', [['Каталог', 'categories', []], ['Поиск', 'search', []]]); }
        $text = ($notice ? $notice."\n\n" : '').$this->text($card['name'], 140)."\nАртикул: ".$this->text($card['sku'], 64);
        $text .= "\nЦена: ".($card['price'] !== null ? $this->money((float)$card['price']) : 'уточняется');
        $text .= "\n".($region === null ? 'Наличие для доставки: выберите регион.' : ($card['available'] ? 'Доступен к добавлению' : 'Недоступен в выбранном регионе'));
        foreach (array_slice($card['characteristics'], 0, 4) as $characteristic) {
            $text .= "\n".$this->text($characteristic['name'], 45).': '.$this->text($characteristic['value'], 70);
        }
        $buttons = [];
        if ($region !== null && $card['available'] && $card['price'] !== null) { $buttons[] = ['Добавить 1 шт.', 'add', ['id' => $id, 'price' => number_format((float)$card['price'], 2, '.', '')]]; }
        if ($card['has_variants']) { $buttons[] = ['Варианты', 'variants', ['id' => $id, 'page' => 1]]; }
        $buttons[] = ['Регион', 'regions', []]; $buttons[] = ['Корзина', 'cart', []];
        $buttons[] = ['К списку', 'products', ['page' => $d->context['page'] ?? 1]];
        return $this->screen($text, $buttons, $card['photo']);
    }

    private function add(TelegramDialogue $d, int $id, mixed $expected): array
    {
        $region = $this->region($d); $card = $this->catalog->card($id, $region);
        if (! $region || ! $card || ! $card['available'] || $card['price'] === null) { return $this->card($d, $id, 'Условия изменились.'); }
        if ($expected !== number_format((float)$card['price'], 2, '.', '')) { return $this->card($d, $id, 'Цена изменилась. Подтвердите добавление ещё раз.'); }
        try { $this->cart->add($d, $id, $expected); }
        catch (ValidationException $e) { return $this->card($d, $id, isset($e->errors()['price']) ? 'Цена изменилась. Подтвердите добавление ещё раз.' : 'Добавление недоступно. Проверьте актуальные условия.'); }
        catch (CartProductUnavailableException) { return $this->card($d, $id, 'Добавление недоступно. Проверьте актуальные условия.'); }
        return $this->cartScreen($d, 'Добавлено 1 шт.');
    }

    private function cartScreen(TelegramDialogue $d, string $notice = ''): array
    {
        $d->stage = 'catalog'; $summary = $this->cart->summary($d);
        $text = ($notice ? $notice."\n\n" : '').'Корзина: '.$summary['count'].' шт.';
        foreach ($summary['items'] as $line) { $text .= "\n".$this->text($line['name'], 90).' — '.$line['quantity'].' шт.'; }
        $text .= $summary['subtotal'] !== null ? "\nТовары: ".$this->money($summary['subtotal']) : "\nЦены требуют уточнения.";
        $text .= "\nИтог с доставкой уточняется при оформлении. Заказ не создан.";
        $buttons = [['Каталог', 'categories', []], ['Поиск', 'search', []], ['Регион', 'regions', []], ['Мои заказы', 'ord_page', ['page'=>1]]];
        if ($summary['count'] > 0) {
            array_unshift($buttons, ['Изменить количество', 'manage_cart', []]);
            if (app(TelegramLegalTerms::class)->current()) { array_unshift($buttons, ['Оформить заказ', 'co_begin', []]); }
        }
        return $this->screen($text, $buttons);
    }

    private function listing(string $title, array $data, string $action, string $nav, ?int $id, array $extra): array
    {
        $buttons = [];
        foreach ($data['items'] as $item) { $buttons[] = [$this->text($item['label'], 90), $action, ['id' => $item['id']]]; }
        if ($data['page'] > 1) { $buttons[] = ['← Назад', $nav, ['id' => $id, 'page' => $data['page'] - 1]]; }
        if ($data['has_more']) { $buttons[] = ['Далее →', $nav, ['id' => $id, 'page' => $data['page'] + 1]]; }
        return $this->screen($title.' · '.$data['page'].($data['items'] ? '' : "\nНичего не найдено."), [...$buttons, ...$extra]);
    }

    private function screen(string $text, array $buttons, ?string $photo = null): array
    {
        return ['text' => mb_substr($text, 0, $photo ? 1000 : 4000), 'photo' => $photo, 'buttons' => array_slice($buttons, 0, 10)];
    }

    private function money(float $price): string { return number_format($price, 2, ',', ' ').' ₽'; }
    private function text(mixed $value, int $limit): string { return mb_substr(trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', strip_tags((string)$value)) ?? ''), 0, $limit); }
}
