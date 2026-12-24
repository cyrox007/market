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

    public function snapshot(Order $order): array
    {
        $settings = app(ConnectionSettings::class)->all();
        $lines = [];
        foreach ($order->items()->orderBy('id')->get() as $item) {
            $this->addLines($lines, 'item-'.$item->id, (string) $item->name,
                (int) $item->quantity, self::minor($item->total), 'delivery', 1);
        }
        $this->addLines($lines, 'delivery', 'Доставка', 1, self::minor($order->delivery_cost), 'delivery', 4);
        $this->addLines($lines, 'assembly', 'Сборка', 1, self::minor($order->assembly_cost), 'assembly', 4);
        foreach ($order->additionalServices as $service) {
            if ($service->pivot->price_type === 'custom') {
                throw new DomainException('custom_service_requires_review');
            }
            $this->addLines($lines, 'service-'.$service->id, (string) $service->pivot->service_name,
                1, self::minor($service->pivot->price), 'delivery', 4);
        }

        if ($lines === [] || array_sum(array_column($lines, 'total')) !== self::minor($order->total)) {
            throw new DomainException('amount_requires_allocation');
        }

        return [
            'lines' => $lines,
            'inn' => $settings['inn'],
            'taxation' => $settings['taxation'],
            'goods_vat' => $settings['goods_vat'],
            'services_vat' => $settings['services_vat'],
            'address' => $settings['settlement_address'],
            'email' => $order->contact_email,
            'phone' => $order->contact_phone,
        ];
    }

    public function build(array $snapshot, string $operation, string $kind, array $allocation, array $methods, array $credit = []): array
    {
        $items = [];
        foreach ($allocation as $key => $minor) {
            $line = $snapshot['lines'][$key];
            $vat = $snapshot[$line['type'] === 4 ? 'services_vat' : 'goods_vat'];
            array_push($items, ...$this->items($line, $minor, $vat, $methods[$key]));
        }

        $total = array_sum($allocation);
        $deferred = array_sum($credit);
        $payments = $kind === 'settlement' ? array_filter([2 => $total - $deferred, 3 => $deferred]) : [1 => $total];
        $request = [
            'Inn' => $snapshot['inn'],
            'Type' => $kind === 'refund' ? 'IncomeReturn' : 'Income',
            'InvoiceId' => $operation,
            'CustomerReceipt' => [
                'IsInternet' => true,
                'Items' => $items,
                'PaymentItems' => array_values(array_map(
                    fn (int $type, int $sum) => ['PaymentType' => $type, 'Sum' => $sum / 100],
                    array_keys($payments), $payments,
                )),
            ],
        ];

        return ['Request' => $this->applyHeader($request, $snapshot), 'allocation' => $allocation, 'methods' => $methods, 'credit' => $credit];
    }

    public function repair(Order $order, array $payload): array
    {
        $settings = app(ConnectionSettings::class)->all();
        $request = &$payload['Request'];
        if ($request['Inn'] !== $settings['inn']) {
            throw new DomainException('fiscal_seller_changed');
        }
        $request = $this->applyHeader($request, [
            'inn' => $settings['inn'], 'taxation' => $settings['taxation'],
            'address' => $settings['settlement_address'], 'email' => $order->contact_email, 'phone' => $order->contact_phone,
        ]);
        foreach ($request['CustomerReceipt']['Items'] as &$item) {
            $vat = $settings[$item['PaymentType'] === 4 ? 'services_vat' : 'goods_vat'];
            $item['Vat'] = $this->vatForMethod($vat, (int) $item['PaymentMethod']);
        }

        return $payload;
    }

    private function applyHeader(array $request, array $settings): array
    {
        if (! preg_match('/^\d{10}(?:\d{2})?$/D', (string) $settings['inn'])
            || ! in_array($settings['taxation'], ConnectionSettings::TAX_SYSTEMS, true)
            || blank($settings['address'])) {
            throw new DomainException('fiscal_settings_invalid');
        }

        $email = filter_var($settings['email'], FILTER_VALIDATE_EMAIL);
        $phone = preg_replace('/[^\d+]/', '', (string) $settings['phone']);
        if (! $email && ! preg_match('/^\+\d{10,15}$/D', $phone)) {
            throw new DomainException('customer_contact_missing');
        }

        $receipt = &$request['CustomerReceipt'];
        unset($receipt['Email'], $receipt['Phone']);
        $receipt['TaxationSystem'] = $settings['taxation'];
        $receipt['BillAddress'] = $settings['address'];
        $receipt += $email ? ['Email' => $email] : ['Phone' => $phone];

        return $request;
    }

    private function addLines(array &$lines, string $key, string $label, int $qty, int $total, string $stage, int $type): void
    {
        if ($total === 0 && $type === 4) {
            return;
        }
        if ($qty < 1 || $total < $qty || blank($label)) {
            throw new DomainException('invalid_receipt_item');
        }

        $unit = intdiv($total, $qty);
        $remainder = $total % $qty;
        foreach ([[$qty - $remainder, $unit], [$remainder, $unit + 1]] as $index => [$count, $price]) {
            if ($count > 0) {
                $lines[$key.($index ? '-rounding' : '')] = [
                    'label' => mb_substr($label, 0, 128), 'qty' => $count, 'unit' => $price,
                    'total' => $count * $price, 'stage' => $stage, 'type' => $type,
                ];
            }
        }
    }

    private function items(array $line, int $minor, ?string $vat, int $method): array
    {
        $vat = $this->vatForMethod($vat, $method);
        $qty = $method === 2 ? min($line['qty'], $minor)
            : ($minor % $line['unit'] === 0 ? intdiv($minor, $line['unit']) : 1);
        $unit = intdiv($minor, $qty);
        $remainder = $minor % $qty;
        $items = [];
        foreach ([[$qty - $remainder, $unit], [$remainder, $unit + 1]] as [$count, $price]) {
            if ($count > 0) {
                $items[] = [
                    'Label' => $line['label'],
                    'Price' => $price / 100,
                    'Quantity' => $count,
                    'Amount' => $price * $count / 100,
                    'Vat' => $vat,
                    'PaymentMethod' => $method,
                    'PaymentType' => $line['type'],
                    'Measure' => $line['type'] === 4 ? 'OTHER' : 'PIECE',
                ];
            }
        }

        return $items;
    }

    private function vatForMethod(?string $vat, int $method): string
    {
        if (! in_array($vat, ConnectionSettings::VAT, true)) {
            throw new DomainException('invalid_receipt_item');
        }
        if (! in_array($method, [1, 2], true)) {
            return $vat;
        }

        return match ($vat) {
            'Vat5' => 'CalculatedVat5105',
            'Vat7' => 'CalculatedVat7107',
            'Vat10' => 'CalculatedVat10110',
            'Vat22' => 'CalculatedVat22122',
            default => $vat,
        };
    }
}
