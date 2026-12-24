<?php

namespace App\Services\Fiscalization;

use App\Models\Order\Order;
use DomainException;

final class ReceiptPayload
{
    public static function minor(mixed $value): int
    {
        return (int) round((float) $value * 100);
    }

    public function prepayment(Order $order, string $operation, int $amount): array
    {
        $config = config('fiscalization');
        if (! preg_match('/^\d{10}(?:\d{2})?$/D', (string) $config['inn'])
            || ! in_array($config['taxation'], ['Common', 'Simple', 'SimpleInOut', 'UnifiedAgricultural', 'Patent'], true)
            || blank($config['settlement_address'])) {
            throw new DomainException('fiscal_settings_invalid');
        }

        $email = filter_var($order->contact_email, FILTER_VALIDATE_EMAIL);
        $phone = preg_replace('/[^\d+]/', '', (string) $order->contact_phone);
        if (! $email && ! preg_match('/^\+\d{10,15}$/D', $phone)) {
            throw new DomainException('customer_contact_missing');
        }

        $items = [];
        $total = 0;
        foreach ($order->items as $item) {
            $minor = self::minor($item->total);
            $this->append($items, (string) $item->name, (int) $item->quantity, $minor, $config['goods_vat'], 1);
            $total += $minor;
        }
        $services = [
            ['Доставка', self::minor($order->delivery_cost)],
            ['Сборка', self::minor($order->assembly_cost)],
        ];
        foreach ($order->additionalServices as $service) {
            if ($service->pivot->price_type !== 'custom') {
                $services[] = [(string) $service->pivot->service_name, self::minor($service->pivot->price)];
            } else {
                throw new DomainException('custom_service_requires_review');
            }
        }
        foreach ($services as [$name, $minor]) {
            if ($minor !== 0) {
                $this->append($items, $name, 1, $minor, $config['services_vat'], 4);
                $total += $minor;
            }
        }
        if ($amount <= 0 || $amount !== self::minor($order->total) || $amount !== $total || $items === []) {
            throw new DomainException('amount_requires_allocation');
        }

        return ['Request' => [
            'Inn' => $config['inn'],
            'Type' => 'Income',
            'InvoiceId' => $operation,
            'CustomerReceipt' => [
                'TaxationSystem' => $config['taxation'],
                'IsInternet' => true,
                'BillAddress' => $config['settlement_address'],
                ...($email ? ['Email' => $email] : ['Phone' => $phone]),
                'Items' => $items,
                'PaymentItems' => [['PaymentType' => 1, 'Sum' => $amount / 100]],
            ],
        ]];
    }

    public function derive(array $payload, string $operation, string $kind, bool $afterHandover): array
    {
        $request = &$payload['Request'];
        $request['InvoiceId'] = $operation;
        $request['Type'] = $kind === 'refund' ? 'IncomeReturn' : 'Income';
        $receipt = &$request['CustomerReceipt'];
        foreach ($receipt['Items'] as &$item) {
            $item['PaymentMethod'] = $kind === 'settlement' || $afterHandover ? 4 : 1;
        }
        $receipt['PaymentItems'][0]['PaymentType'] = $kind === 'settlement' ? 2 : 1;

        return $payload;
    }

    private function append(array &$items, string $name, int $quantity, int $minor, ?string $vat, int $type): void
    {
        if ($quantity < 1 || $minor < $quantity || blank($name)
            || ! in_array($vat, ['VatNo', 'Vat0', 'Vat5', 'Vat7', 'Vat10', 'Vat22'], true)) {
            throw new DomainException('invalid_receipt_item');
        }

        $unit = intdiv($minor, $quantity);
        $remainder = $minor % $quantity;
        foreach ([[$quantity - $remainder, $unit], [$remainder, $unit + 1]] as [$count, $price]) {
            if ($count > 0) {
                $items[] = [
                    'Label' => mb_substr($name, 0, 128),
                    'Price' => $price / 100,
                    'Quantity' => $count,
                    'Amount' => $price * $count / 100,
                    'Vat' => $vat,
                    'PaymentMethod' => 1,
                    'PaymentType' => $type,
                    'Measure' => $type === 4 ? 'OTHER' : 'PIECE',
                ];
            }
        }
    }
}
