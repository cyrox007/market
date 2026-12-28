<?php

namespace App\Actions\Integration\Integration1C;

use App\Models\Order\Order;
use App\Support\Integration\OrderSyncEmailNormalizer;
use App\Models\Order\OrderItem;
use App\Models\Payment\PaymentMethod;
use App\Models\Product\Product;
use Illuminate\Support\Str;
use Vanilo\Payment\Models\PaymentStatusProxy;

class BuildOrderSyncPayloadAction
{
    public function __construct(
        private readonly OrderSyncEmailNormalizer $emailNormalizer,
    ) {
    }

    public function execute(Order $order): array
    {
        $order->loadMissing([
            'items.product.parentProduct',
            'address',
            'deliveryHandlingType',
        ]);

        return [
            'orderId' => (int) $order->id,
            'createdAt' => $this->formatCreatedAt($order),
            'fullName' => (string) ($order->contact_name ?? ''),
            'address' => $this->formatAddress($order),
            'addressExternalId' => $order->fulfillment_snapshot['address_directory']['external_id']
                ?? ($order->delivery_type === 'pickup' ? null : ($order->checkout_snapshot !== null
                    ? ($order->checkout_snapshot['address']['directory_external_id'] ?? null) : $order->address?->directory_external_id)),
            'addressDetails' => $order->fulfillment_snapshot['address_directory']['details'] ?? null,
            ...(($order->fulfillment_snapshot['address_directory']['source'] ?? null) === 'manual_building' ? [
                'addressSource' => 'manual_building',
                'addressLatitude' => $order->fulfillment_snapshot['address_directory']['latitude'],
                'addressLongitude' => $order->fulfillment_snapshot['address_directory']['longitude'],
            ] : []),
            ...app(\App\Services\Address\FulfillmentAddress::class)->integrationCodes($order->fulfillment_snapshot['address_directory'] ?? null),
            'addressKladrHierarchy' => collect($order->fulfillment_snapshot['address_directory']['path'] ?? [])
                ->filter(fn (array $node): bool => filled($node['kladrCode'] ?? null))
                ->map(fn (array $node): array => ['kind' => $node['kind'], 'code' => (string) $node['kladrCode']])
                ->values()->all(),
            // A multi-source kit has no single warehouse. Do not report the
            // lead warehouse as the source for ALL SKU lines.
            'warehouseExternalId' => ($order->fulfillment_snapshot['multi_warehouse'] ?? false)
                ? null : ($order->fulfillment_snapshot['warehouse_external_id'] ?? null),
            ...(! empty($order->fulfillment_snapshot['pickup_destination']) ? [
                'pickupWarehouseExternalId' => $order->fulfillment_snapshot['pickup_destination']['warehouse_external_id'],
            ] : []),
            'phone' => (string) ($order->contact_phone ?? ''),
            'email' => $this->emailNormalizer->normalize($order->contact_email, (int) $order->id),
            'pickFromStore' => (bool) ($order->delivery_type === 'pickup'),
            'delivery' => (string) ($order->delivery_type === 'pickup' ? 'Самовывоз' : 'Курьером'),
            'deliveryCost' => round(max(0, (float) ($order->delivery_cost ?? 0) - $this->resolveLiftCost($order)), 2),
            'lift' => $this->formatLiftDescription($order),
            'liftCost' => $this->resolveLiftCost($order),
            'assemblyCost' => round((float) $order->assembly_cost, 2),
            'additionalServicesCost' => round((float) ($order->fulfillment_snapshot['additional_services_cost'] ?? 0), 2),
            'subtotal' => round((float) $order->subtotal, 2),
            'total' => round((float) $order->total, 2),
            'payment' => $this->resolvePaymentLabel($order),
            'products' => $this->buildProducts($order),
            'status' => (string) $order->status,
        ];
    }

    private function formatCreatedAt(Order $order): ?string
    {
        if ($order->created_at === null) {
            return null;
        }

        return $order->created_at->clone()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Текст услуги подъёма/разгрузки для 1С (тип обработки + этаж).
     */
    private function formatLiftDescription(Order $order): string
    {
        $type = $order->deliveryHandlingType;
        if ($type === null) {
            return '';
        }

        $name = trim((string) ($type->name ?? ''));
        $floor = $order->delivery_floor;

        if ($type->requires_floor && $floor !== null) {
            $suffix = 'на ' . $floor . ' этаж';
            if ($name !== '') {
                return $name . ', ' . $suffix;
            }

            return 'Подъём ' . $suffix;
        }

        return $name;
    }

    /**
     * Warehouse quotes preserve lifting separately. Legacy orders have no breakdown.
     */
    private function resolveLiftCost(Order $order): float
    {
        return round((float) ($order->fulfillment_snapshot['handling_cost'] ?? 0), 2);
    }

    /**
     * Способ оплаты — человекочитаемое имя из справочника payment_methods (как ожидает контракт 1С).
     */
    private function resolvePaymentLabel(Order $order): string
    {
        if (filled($order->payment_method)) {
            $name = PaymentMethod::query()
                ->where('code', $order->payment_method)
                ->value('name');
            if (filled($name)) {
                return (string) $name;
            }
        }

        return $this->resolvePaymentStatusLabel($order);
    }

    private function formatAddress(Order $order): string
    {
        if (filled($order->address_snapshot)) {
            return (string) $order->address_snapshot;
        }
        if ($order->checkout_snapshot !== null) {
            $saved = $order->checkout_snapshot['address'] ?? [];
            return $saved['full_address'] ?? implode(', ', array_filter([
                $saved['city'] ?? null, $saved['street'] ?? null, $saved['house'] ?? null,
                filled($saved['apartment'] ?? null) ? 'кв. '.$saved['apartment'] : null,
            ]));
        }
        if ($order->address === null) {
            return '';
        }

        $parts = array_filter([
            $order->address->city ? 'г. ' . $order->address->city : null,
            $order->address->street ? 'ул. ' . $order->address->street : null,
            $order->address->house ? 'д. ' . $order->address->house : null,
            $order->address->apartment ? 'кв. ' . $order->address->apartment : null,
        ]);

        return implode(', ', $parts);
    }

    private function resolvePaymentStatusLabel(Order $order): string
    {
        if ($order->payments()->get()->contains(fn ($payment) =>
            $payment->getStatus()->equals(PaymentStatusProxy::PAID()) || (float) $payment->getAmountPaid() > 0.0)) {
            return 'Оплачен';
        }

        return 'Не оплачен';
    }

    private function buildProducts(Order $order): array
    {
        $products = [];
        $sourceBySku = [];
        $allocations = $order->fulfillment_snapshot['warehouse_allocations'] ?? [];
        if ($allocations === [] && collect($order->fulfillment_snapshot['items'] ?? [])->sum('preorder_quantity') > 0) {
            $allocations = [$order->fulfillment_snapshot];
        }
        foreach ($allocations as $source) {
            foreach ($source['items'] ?? [] as $line) {
                $sourceBySku[(int) $line['product_id']][] = [
                    'warehouseExternalId' => (string) $source['warehouse_external_id'],
                    'quantity' => (int) $line['quantity'],
                    'preorder_quantity' => (int) ($line['preorder_quantity'] ?? 0),
                ];
            }
        }

        foreach ($order->items as $item) {
            $product = $item->product;
            if ($product === null) {
                continue;
            }

            $isVariant = method_exists($product, 'isVariant') && $product->isVariant();
            $parent = $isVariant ? $product->parentProduct : null;

            $productExternalId = (string) ($isVariant ? ($parent?->external_id ?? '') : ($product->external_id ?? ''));
            if ($productExternalId === '') {
                $productExternalId = (string) ($product->external_id ?? $product->id);
            }

            $modifications = [];
            if ($isVariant && !empty($product->external_id)) {
                $modifications[] = (string) $product->external_id;
            }

            [$catalogUnit, $paidUnit] = $this->resolveLinePrices($product, $item);

            $baseLine = [
                'productId' => $this->normalizeExternalId($productExternalId),
                'modifications' => $modifications,
                'quantity' => (int) $item->quantity,
                'price' => round($catalogUnit, 2),
                'promoPrice' => round($paidUnit, 2),
            ];
            if (! $sourceBySku) {
                $products[] = $baseLine;
                continue;
            }
            $remaining = (int) $item->quantity;
            if (! isset($sourceBySku[(int) $product->id])) {
                throw new \LogicException('Missing warehouse allocation for order SKU.');
            }
            foreach ($sourceBySku[(int) $product->id] as &$source) {
                $take = min($remaining, $source['quantity']);
                if ($take > 0) {
                    $preordered = max(0, $take - ($source['quantity'] - $source['preorder_quantity']));
                    $products[] = array_replace($baseLine, [
                        'quantity' => $take, 'warehouseExternalId' => $source['warehouseExternalId'],
                        ...($preordered > 0 ? ['preorderQuantity' => $preordered] : []),
                    ]);
                    $source['quantity'] -= $take;
                    $source['preorder_quantity'] -= $preordered;
                    $remaining -= $take;
                }
            }
            unset($source);
            if ($remaining !== 0) {
                throw new \LogicException('Warehouse allocation does not cover order quantities.');
            }
        }

        return $products;
    }

    /**
     * @return array{0: float, 1: float} Каталожная цена за единицу и фактическая (акционная) за единицу.
     */
    private function resolveLinePrices(Product $product, OrderItem $item): array
    {
        $paidUnit = (float) $item->price;
        if (isset($item->pricing_snapshot['bundle_pricing'])) {
            return [max($paidUnit, (float) $item->pricing_snapshot['bundle_pricing']['base_unit_price']), $paidUnit];
        }
        $original = $product->getOriginalPrice();
        if ($original !== null && $original > $paidUnit) {
            return [$original, $paidUnit];
        }

        return [$paidUnit, $paidUnit];
    }

    private function normalizeExternalId(string $externalId): string
    {
        return Str::of($externalId)->trim()->toString();
    }
}
