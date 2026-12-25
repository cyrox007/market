<?php
namespace App\Services\Telegram;

use App\Models\TelegramDialogue;
use App\Rules\PhoneNumberRule;
use App\Support\PhoneNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Guest checkout screens; state and callback actions are owned by the locked dialogue. */
final class CheckoutDialogue
{
    public function __construct(private TelegramCart $cart, private TelegramLegalTerms $terms, private TelegramCheckoutQuote $quote, private TelegramCheckoutCreate $create) {}

    public function start(TelegramDialogue $dialogue): array
    {
        $terms = $this->terms->current();
        if (! $terms) {
            $this->clear($dialogue); $dialogue->stage = 'catalog';
            $history = $dialogue->last_order_number ? "\nПоследний созданный в этом чате заказ: ".$dialogue->last_order_number.'.' : '';
            return $this->screen('Оформление новых заказов через Telegram пока недоступно.'.$history, [['Корзина', 'cart', []]]);
        }
        if ($this->cart->summary($dialogue)['count'] === 0) {
            $this->clear($dialogue); $dialogue->stage = 'catalog';
            return $this->screen($dialogue->last_order_number ? 'Последний созданный в этом чате заказ: '.$dialogue->last_order_number.'. Корзина пуста.' : 'Корзина пуста.', [['Каталог', 'categories', []]]);
        }
        if (! $dialogue->region_id) { $dialogue->stage = 'catalog'; return $this->screen('Сначала выберите регион.', [['Регион', 'regions', []]]); }
        if (! $this->quote->cashAvailable($dialogue)) { $this->clear($dialogue); $dialogue->stage = 'catalog'; return $this->screen('В выбранном регионе оплата наличными недоступна. Оформление через Telegram невозможно.', [['Регион', 'regions', []], ['Корзина', 'cart', []]]); }
        $context = $dialogue->checkout_context;
        if (is_array($context) && $dialogue->checkout_expires_at?->isFuture() && ($context['terms'] ?? null) === $terms) {
            $step = $context['step'] ?? 'checkout_consent';
            $dialogue->stage = $step;
            if ($step === 'checkout_review') { return $this->review($dialogue); }
            if ($step === 'checkout_address_options' || $step === 'checkout_pickup_options') { return $this->addressPrompt($dialogue); }
            if ($step === 'checkout_pickup_point') { return $this->pickupPoints($dialogue); }
            return $this->prompt($dialogue, $step);
        }
        $this->clear($dialogue);
        $dialogue->checkout_context = ['terms' => $terms, 'step' => 'checkout_consent'];
        $dialogue->checkout_expires_at = now()->addMinutes(30);
        $dialogue->stage = 'checkout_consent';
        return $this->prompt($dialogue, 'checkout_consent');
    }

    public function input(TelegramDialogue $dialogue, string $input): array
    {
        if (! $this->valid($dialogue)) { return $this->start($dialogue); }
        $context = $dialogue->checkout_context;
        $step = $context['step'];
        switch ($step) {
            case 'checkout_name':
                if (Validator::make(['name' => $input], ['name' => 'required|string|min:2|max:255'])->fails()) { return $this->prompt($dialogue, $step, 'Введите имя.'); }
                $context['contact']['contact_name'] = $input;
                $this->step($dialogue, $context, 'checkout_phone'); return $this->prompt($dialogue, 'checkout_phone');
            case 'checkout_phone':
                $phone = PhoneNumber::normalize($input);
                if (Validator::make(['phone' => $phone], ['phone' => ['required', new PhoneNumberRule]])->fails()) { return $this->prompt($dialogue, $step, 'Некорректный телефон.'); }
                $context['contact']['contact_phone'] = $phone;
                $this->step($dialogue, $context, 'checkout_email'); return $this->prompt($dialogue, 'checkout_email');
            case 'checkout_email':
                if (Validator::make(['email' => $input], ['email' => 'required|email|max:255'])->fails()) { return $this->prompt($dialogue, $step, 'Введите действительный email.'); }
                $context['contact']['contact_email'] = $input;
                $this->step($dialogue, $context, 'checkout_delivery'); return $this->prompt($dialogue, 'checkout_delivery');
            case 'checkout_address':
                try { $candidates = $this->quote->candidates($context['selection']['delivery_type'], $input); }
                catch (ValidationException) { return $this->addressPrompt($dialogue, 'Уточните запрос.'); }
                catch (RuntimeException $e) { if ($e instanceof QueryException) { throw $e; } return $this->addressPrompt($dialogue, 'Справочник временно недоступен.'); }
                if (! $candidates) { return $this->addressPrompt($dialogue, 'Не найдено. Попробуйте уточнить.'); }
                $buttons = array_map(fn ($row) => [$this->label($row['label'], 90), 'co_address', ['id' => $row['id']]], $candidates);
                $buttons[] = ['Другой адрес', 'co_other_address', []];
                $this->step($dialogue, $context, 'checkout_address_options');
                return $this->screen('Выберите точный вариант из справочника.', $buttons);
            case 'checkout_details':
                if (mb_strlen($input) > 100) { return $this->prompt($dialogue, $step, 'Не более 100 символов.'); }
                $context['selection']['delivery_details'] = ['apartment' => $input];
                $dialogue->checkout_context = $context; return $this->review($dialogue);
            default:
                return $this->prompt($dialogue, $step);
        }
    }

    public function action(TelegramDialogue $dialogue, string $action, array $args): array
    {
        if ($action === 'co_begin') { return $this->start($dialogue); }
        if ($action === 'co_abort') { $this->clear($dialogue); $dialogue->stage = 'catalog'; return $this->screen('Черновик оформления удалён. Корзина сохранена.', [['Корзина', 'cart', []]]); }
        if (! $this->valid($dialogue)) { return $this->start($dialogue); }
        $context = $dialogue->checkout_context; $step = $context['step'];
        switch ($action) {
            case 'co_consent':
                if ($step !== 'checkout_consent') { return $this->start($dialogue); }
                $context['consented_at'] = now()->toISOString(); $context['contact'] = [];
                $this->step($dialogue, $context, 'checkout_name'); return $this->prompt($dialogue, 'checkout_name');
            case 'co_delivery': case 'co_pickup':
                if ($step !== 'checkout_delivery') { return $this->start($dialogue); }
                $context['selection'] = ['delivery_type' => $action === 'co_delivery' ? 'delivery' : 'pickup'];
                return $this->addressPrompt($dialogue, '', $context);
            case 'co_other_address':
                if (! isset($context['selection']['delivery_type'])) { return $this->start($dialogue); }
                $context['selection'] = ['delivery_type' => $context['selection']['delivery_type']];
                unset($context['quote'], $context['key']); return $this->addressPrompt($dialogue, '', $context);
            case 'co_address':
                if ($step !== 'checkout_address_options' || ! is_string($args['id'] ?? null)) { return $this->start($dialogue); }
                $mode = $context['selection']['delivery_type'];
                try { $this->quote->address($dialogue, $mode, $args['id']); }
                catch (ValidationException) { return $this->addressPrompt($dialogue, 'Адрес не подтверждён или не соответствует региону.'); }
                catch (RuntimeException $e) { if ($e instanceof QueryException) { throw $e; } return $this->addressPrompt($dialogue, 'Справочник временно недоступен.'); }
                if ($mode === 'delivery') {
                    $context['selection']['directory_external_id'] = $args['id'];
                    $this->step($dialogue, $context, 'checkout_details'); return $this->prompt($dialogue, 'checkout_details');
                }
                $context['selection']['pickup_directory_external_id'] = $args['id'];
                $this->step($dialogue, $context, 'checkout_pickup_point'); return $this->pickupPoints($dialogue);
            case 'co_skip_details':
                if ($step !== 'checkout_details') { return $this->start($dialogue); }
                $context['selection']['delivery_details'] = [];
                $dialogue->checkout_context = $context; return $this->review($dialogue);
            case 'co_pick_point':
                if ($step !== 'checkout_pickup_point') { return $this->start($dialogue); }
                $context['selection']['warehouse_id'] = (int)($args['warehouse'] ?? 0);
                $context['selection']['store_id'] = isset($args['store']) ? (int)$args['store'] : null;
                $dialogue->checkout_context = $context; return $this->review($dialogue);
            case 'co_retry': return $this->review($dialogue);
            case 'co_change_contacts':
                $context['contact'] = []; unset($context['quote'], $context['key']);
                $this->step($dialogue, $context, 'checkout_name'); return $this->prompt($dialogue, 'checkout_name');
            case 'co_change_receive':
                unset($context['selection'], $context['quote'], $context['key']);
                $this->step($dialogue, $context, 'checkout_delivery'); return $this->prompt($dialogue, 'checkout_delivery');
            case 'co_assembly':
                if ($step !== 'checkout_review' || ! ($context['quote']['assembly_available'] ?? false) || ($context['quote']['assembly_required'] ?? false)) { return $this->review($dialogue); }
                $context['selection']['requires_assembly'] = ! ($context['quote']['assembly_selected'] ?? false);
                $dialogue->checkout_context = $context; return $this->review($dialogue);
            case 'co_confirm':
                if ($step !== 'checkout_review') { return $this->start($dialogue); }
                return $this->confirm($dialogue);
            default: return $this->screen('Кнопка устарела. Используйте /checkout.', []);
        }
    }

    private function prompt(TelegramDialogue $d, string $step, string $notice = ''): array
    {
        $context = $d->checkout_context ?? [];
        $text = match ($step) {
            'checkout_consent' => "Оформление как гость. Перед вводом контактов ознакомьтесь с условиями:\nОферта: ".$context['terms']['offer_url']."\nПерсональные данные: ".$context['terms']['privacy_url']."\nПодтвердите обработку данных для заказа. Рекламная подписка не включается.",
            'checkout_name' => 'Введите имя и фамилию получателя.',
            'checkout_phone' => 'Введите телефон получателя (+7).',
            'checkout_email' => 'Введите обязательный email для заказа.',
            'checkout_delivery' => 'Выберите получение: доставка или самовывоз.',
            'checkout_details' => 'Введите квартиру или офис (если есть), либо пропустите.',
            'checkout_address' => ($context['selection']['delivery_type'] ?? '') === 'delivery' ? 'Введите город, улицу и номер дома, без квартиры или контактов.' : 'Введите населённый пункт для самовывоза.',
            default => 'Продолжите оформление через /checkout.',
        };
        $buttons = match ($step) {
            'checkout_consent' => [['Согласен на обработку данных', 'co_consent', []]],
            'checkout_delivery' => [['Доставка', 'co_delivery', []], ['Самовывоз', 'co_pickup', []]],
            'checkout_details' => [['Пропустить', 'co_skip_details', []]],
            default => [],
        };
        $buttons[] = ['Отменить оформление', 'co_abort', []];
        return $this->screen(($notice ? $notice."\n" : '').$text, $buttons);
    }

    private function addressPrompt(TelegramDialogue $d, string $notice = '', ?array $context = null): array
    {
        $this->step($d, $context ?? $d->checkout_context, 'checkout_address');
        return $this->prompt($d, 'checkout_address', $notice);
    }

    private function pickupPoints(TelegramDialogue $d): array
    {
        $context = $d->checkout_context;
        try { $options = $this->quote->pickupOptions($d, $context['selection']['pickup_directory_external_id']); }
        catch (ValidationException) { return $this->addressPrompt($d, 'Самовывоз недоступен по выбранному адресу.'); }
        catch (RuntimeException $e) { if ($e instanceof QueryException) { throw $e; } return $this->addressPrompt($d, 'Самовывоз временно не удалось проверить.'); }
        $buttons = [];
        foreach ($options as $option) { $buttons[] = [$this->label($option['name'].' — '.$option['address'], 90), 'co_pick_point', ['warehouse' => $option['warehouse_id'], 'store' => $option['store_id']]]; }
        $buttons[] = ['Другой населённый пункт', 'co_other_address', []];
        $buttons[] = ['Изменить получение', 'co_change_receive', []];
        return $this->screen($options ? 'Выберите доступную точку самовывоза.' : 'Нет доступной точки для всей корзины.', $buttons);
    }

    private function review(TelegramDialogue $d, string $notice = ''): array
    {
        $context = $d->checkout_context;
        if (! isset($context['contact']['contact_email'], $context['selection'])) { return $this->start($d); }
        try { $quote = $this->quote->quote($d, $context['selection']); }
        catch (ValidationException) { return $this->unavailable($d, 'Корзина, адрес, наличие или оплата недоступны. Уточните условия.'); }
        catch (RuntimeException $e) { if ($e instanceof QueryException) { throw $e; } return $this->unavailable($d, 'Не удалось рассчитать условия. Повторите позже.'); }
        return $this->showQuote($d, $quote, $notice);
    }

    private function showQuote(TelegramDialogue $d, array $quote, string $notice): array
    {
        $context = $d->checkout_context;
        $context['selection'] = $quote['selection']; $context['quote'] = $quote; $context['key'] = bin2hex(random_bytes(24));
        $context['quote_expires_at'] = now()->addMinutes(10)->toISOString();
        $this->step($d, $context, 'checkout_review');
        $text = ($notice ? $notice."\n\n" : '')."Проверьте заказ:\n";
        foreach ($quote['lines'] as $line) { $text .= $this->label($line['name'], 60).' × '.$line['quantity'].' — '.$this->money((float)$line['subtotal'])."\n"; }
        $text .= 'Товары: '.$this->money($quote['subtotal'])."\n".'Доставка: '.$this->money($quote['delivery_cost'])."\n".'Сборка: '.$this->money($quote['assembly_cost'])."\n".'Дополнительные услуги: '.$this->money($quote['additional_services_cost'])."\n".'Итого: '.$this->money($quote['total'])."\n";
        $text .= ($quote['selection']['delivery_type'] === 'delivery' ? 'Адрес доставки: ' : 'Самовывоз: ').$this->label($quote['address'], 200)."\n";
        if ($detail = $quote['selection']['delivery_details']['apartment'] ?? null) { $text .= 'Квартира/офис: '.$this->label($detail, 100)."\n"; }
        if ($quote['estimate']) { $text .= 'Ориентировочно: '.$this->label($quote['estimate'], 100)."\n"; }
        $text .= 'Оплата: наличными при получении. Получатель: '.$this->label($context['contact']['contact_name'], 80)."\nТелефон: …".substr($context['contact']['contact_phone'], -4)."\nEmail: ".$this->maskEmail($context['contact']['contact_email'])."\nПодтверждая, вы принимаете оферту и обработку данных для заказа; сумма и наличие проверятся повторно.";
        $buttons = [['Подтверждаю заказ', 'co_confirm', []], ['Изменить контакты', 'co_change_contacts', []], ['Изменить получение', 'co_change_receive', []], ['Корзина', 'cart', []], ['Отменить оформление', 'co_abort', []]];
        if ($quote['assembly_available'] && ! $quote['assembly_required']) { array_unshift($buttons, [$quote['assembly_selected'] ? 'Убрать сборку' : 'Добавить сборку', 'co_assembly', []]); }
        return $this->screen($text, $buttons);
    }

    private function confirm(TelegramDialogue $d): array
    {
        $context = $d->checkout_context; $old = $context['quote'] ?? null;
        if (! is_array($old) || ! isset($context['quote_expires_at']) || Carbon::parse($context['quote_expires_at'])->lte(now())) { return $this->review($d, 'Расчёт устарел. Подтвердите новый итог.'); }
        try { $fresh = $this->quote->quote($d, $context['selection']); }
        catch (ValidationException) { return $this->unavailable($d, 'Условия изменились. Заказ не создан.'); }
        catch (RuntimeException $e) { if ($e instanceof QueryException) { throw $e; } return $this->unavailable($d, 'Условия временно недоступны. Заказ не создан.'); }
        if (! hash_equals($old['pricing_signature'], $fresh['pricing_signature']) || ! hash_equals($old['fulfillment_signature'], $fresh['fulfillment_signature']) || number_format((float)$old['total'], 2, '.', '') !== number_format((float)$fresh['total'], 2, '.', '')) {
            return $this->showQuote($d, $fresh, 'Условия изменились. Проверьте и подтвердите новый итог.');
        }
        $result = $this->create->create($d, $context);
        if ($result['status'] === 'changed') { return $this->review($d, 'Условия изменились при оформлении. Подтвердите новый итог.'); }
        if ($result['status'] !== 'created') { return $this->unavailable($d, 'Не удалось оформить заказ. Проверьте условия и повторите.'); }
        $d->last_order_number = $result['number']; $this->clear($d); $d->stage = 'checkout_done';
        return $this->screen('Заказ создан: '.$result['number'].'. Оплата наличными при получении. Менеджер обработает заказ. Сохраните номер.', [['Каталог', 'categories', []], ['Корзина', 'cart', []]]);
    }

    private function unavailable(TelegramDialogue $d, string $message): array
    {
        $context = $d->checkout_context; unset($context['quote'], $context['key']);
        $this->step($d, $context, 'checkout_review');
        return $this->screen($message, [['Пересчитать', 'co_retry', []], ['Изменить получение', 'co_change_receive', []], ['Корзина', 'cart', []], ['Отменить оформление', 'co_abort', []]]);
    }

    private function valid(TelegramDialogue $d): bool
    {
        $terms = $this->terms->current();
        return $terms !== null && $d->checkout_expires_at?->isFuture() && ($d->checkout_context['terms'] ?? null) === $terms;
    }

    public function clear(TelegramDialogue $d): void
    {
        $d->checkout_context = null; $d->checkout_expires_at = null;
        if (str_starts_with($d->stage, 'checkout_')) { $d->stage = 'ready'; }
    }

    private function step(TelegramDialogue $d, array $context, string $step): void
    { $context['step'] = $step; $d->checkout_context = $context; $d->stage = $step; }
    private function screen(string $text, array $buttons): array { return ['text' => mb_substr($text, 0, 4000), 'photo' => null, 'buttons' => $buttons]; }
    private function label(string $text, int $length): string { return mb_substr(trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', strip_tags($text)) ?? ''), 0, $length); }
    private function money(float $price): string { return number_format($price, 2, ',', ' ').' ₽'; }
    private function maskEmail(string $email): string { [$local,$host] = array_pad(explode('@', $email, 2), 2, ''); return mb_substr($local, 0, 1).'…@'.$host; }
}
