<?php

namespace App\Services\Product;

use App\Models\Product\Product;
use App\Models\Pricing\PrivatePriceLink;
use App\Models\Shipping\ShippingLocation;
use App\Services\Pricing\PrivateOfferAccess;
use Illuminate\Validation\ValidationException;

class BundlePricing
{
    /** The selected kit SKU owns the offer; physical components never inherit
     * individual grants inside this composition. Cart callers scope the saved line
     * before entering; direct calls use the existing session/header context. */
    public function pricedItems(array $composition, iterable $items, ?ShippingLocation $region): array
    {
        $access = app(PrivateOfferAccess::class);
        $ordinary = $access->withoutGrants(fn () => $access->pricedItems($items, $region));
        // Resolve eligibility after ordinary calculation so a link expiring during
        // that calculation cannot be applied to the aggregate result.
        $primary = (int) $composition['primary_sku_id'];
        $grant = $access->grants()->get($primary);
        $expired = $grant === null && $access->expectedFor($primary);
        foreach ($ordinary as &$line) {
            $line['expired_offer'] = $expired;
            $line['pricing_snapshot']['private_offer_id'] = $grant?->id;
            if ($grant !== null) {
                $line['pricing_snapshot']['private_offer_price'] = (float) $grant->price;
                $line['pricing_snapshot']['private_offer_quantity'] = (int) $composition['bundle_quantity'];
                $line['pricing_snapshot']['private_offer_applied'] = true;
                $line['pricing_snapshot']['rule_id'] = null;
                $line['pricing_snapshot']['rule_name'] = null;
                $line['pricing_snapshot']['rule'] = null;
                $line['pricing_snapshot']['combination'] = 'private_exact';
            }
        }
        unset($line);
        return $this->apply($composition, $ordinary, $grant);
    }

    /** Allocate the final whole-set price in kopecks, preserving existing ordinary
     * fixed-price precedence and giving the exact private offer absolute priority. */
    public function apply(array $composition, array $lines, ?PrivatePriceLink $grant = null): array
    {
        if ($grant !== null && (int) $grant->product_id !== (int) $composition['primary_sku_id']) {
            throw new \LogicException('Private offer does not belong to selected bundle SKU.');
        }
        $price = Product::query()->when(request()->attributes->get('pricing_checkout_lock') && \Illuminate\Support\Facades\DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->findOrFail($composition['primary_sku_id'])->bundle_price;
        if ($price !== null && (! is_numeric($price) || $price <= 0 || $price > 99999999.99)) {
            throw ValidationException::withMessages(['bundle_price' => 'Недопустимая цена комплекта.']);
        }
        $weights = array_map(fn ($line) => max(0, (int) round($line['price'] * 100)) * $line['quantity'], $lines);
        $ordinaryTarget = $price === null ? array_sum($weights) : (int) round((float) $price * 100) * $composition['bundle_quantity'];
        $privateTarget = $grant === null ? null : (int) round((float) $grant->price * 100) * $composition['bundle_quantity'];
        $privateApplied = $privateTarget !== null;
        if ($price === null && ! $privateApplied) {
            return $lines;
        }
        $target = $privateApplied ? $privateTarget : $ordinaryTarget;
        $weight = array_sum($weights);
        if ($weight === 0) {
            $weights = array_column($lines, 'quantity');
            $weight = array_sum($weights);
        }
        $shares = [];
        foreach ($lines as $i => $line) {
            $exact = $target * ($weights[$i] / $weight);
            $shares[$i] = ['cents' => (int) floor($exact), 'fraction' => $exact - floor($exact)];
        }
        $remaining = $target - array_sum(array_column($shares, 'cents'));
        $indices = array_keys($lines);
        usort($indices, fn ($a, $b) => ($shares[$b]['fraction'] <=> $shares[$a]['fraction']) ?: ($lines[$a]['product_id'] <=> $lines[$b]['product_id']));
        for ($i = 0; $i < $remaining; $i++) {
            $shares[$indices[$i % count($indices)]]['cents']++;
        }
        $result = [];
        foreach ($lines as $i => $line) {
            $qty = (int) $line['quantity'];
            $cents = $shares[$i]['cents'];
            $unit = intdiv($cents, $qty);
            $extraUnits = $cents % $qty;
            foreach ([[$qty - $extraUnits, $unit], [$extraUnits, $unit + 1]] as [$units, $unitPrice]) {
                if ($units === 0) {
                    continue;
                }
                $result[] = [...$line, 'quantity' => $units, 'price' => $unitPrice / 100,
                    'pricing_snapshot' => [...($line['pricing_snapshot'] ?? []), 'price' => $unitPrice / 100, 'bundle_pricing' => [
                        'mode' => $privateApplied ? 'private_exact' : 'fixed', 'price_per_bundle' => (float) ($target / $composition['bundle_quantity'] / 100),
                        'bundle_quantity' => $composition['bundle_quantity'],
                        'base_unit_price' => $line['price'],
                        ...($grant === null ? [] : ['private_offer_id' => $grant->id, 'ordinary_price_per_bundle' => (float) ($ordinaryTarget / $composition['bundle_quantity'] / 100)]),
                    ]],
                ];
            }
        }

        return $result;
    }

    /** Weighted prices for shipping thresholds, including split kopeck lines. */
    public function unitPrices(array $lines): array
    {
        return collect($lines)->groupBy('product_id')->map(fn ($rows) => $rows->sum(fn ($row) => $row['price'] * $row['quantity']) / $rows->sum('quantity'))->all();
    }
}
