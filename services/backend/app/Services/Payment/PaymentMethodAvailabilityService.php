<?php

namespace App\Services\Payment;

use App\Models\Payment\PaymentMethod;
use App\Models\Shipping\ShippingLocation;
use App\Services\Payment\Contracts\PaymentMethodAvailabilityInterface;
use Illuminate\Support\Collection;

/**
 * Сервис для проверки доступности методов оплаты
 * Реализует PaymentMethodAvailabilityInterface
 */
class PaymentMethodAvailabilityService implements PaymentMethodAvailabilityInterface
{
    /**
     * Получить доступные методы оплаты для локации
     */
    public function getAvailablePaymentMethods(?ShippingLocation $location, bool $currentRead = false): Collection
    {
        // Если локация не указана, возвращаем все активные методы
        if (!$location) {
            return PaymentMethod::active()->ordered()->when($currentRead, fn ($query) => $query->lockForUpdate())->get();
        }

        // For an explicit checkout transaction re-read current pivot/method rows
        // rather than the earlier InnoDB consistent snapshot.
        $paymentMethods = $currentRead ? $this->lockedEffectiveMethods($location) : $location->getEffectivePaymentMethods();

        if ($paymentMethods->isEmpty()) {
            // Если методов оплаты нет, возвращаем все активные методы (fallback)
            return PaymentMethod::active()->ordered()->when($currentRead, fn ($query) => $query->lockForUpdate())->get();
        }

        // Сортируем по sort_order из pivot
        return $paymentMethods->sortBy(function ($method) use ($location) {
            $locationIds = array_reverse($location->getAncestorsIds());
            
            foreach ($locationIds as $locId) {
                $tempLocation = ShippingLocation::find($locId);
                if ($tempLocation) {
                    $pivot = $tempLocation->paymentMethods()
                        ->where('payment_methods.id', $method->id)
                        ->wherePivot('is_active', true)
                        ->first()?->pivot;
                    
                    if ($pivot) {
                        return $pivot->sort_order ?? 999;
                    }
                }
            }
            
            return $method->sort_order ?? 999;
        })->values();
    }

    /** Same nearest configured ancestor/fallback rule, using current reads. */
    private function lockedEffectiveMethods(ShippingLocation $location): Collection
    {
        if (\Illuminate\Support\Facades\DB::transactionLevel() === 0) { throw new \LogicException('Current payment availability requires a transaction.'); }
        $id = $location->id;
        $seen = [];
        while ($id !== null) {
            if (isset($seen[$id])) { throw new \LogicException('Invalid payment location hierarchy.'); }
            $seen[$id] = true;
            $node = ShippingLocation::whereKey($id)->lockForUpdate()->firstOrFail();
            // Lock all existing scoped pivot rows, including disabled ones, before selecting active methods.
            \Illuminate\Support\Facades\DB::table('payment_method_shipping_location')->where('shipping_location_id', $id)->lockForUpdate()->get();
            $methods = $node->activePaymentMethods()->lockForUpdate()->get();
            if ($methods->isNotEmpty()) { return $methods; }
            $id = $node->parent_id;
        }
        return collect();
    }

    /**
     * Проверить, доступен ли метод оплаты для локации
     */
    public function isPaymentMethodAvailable(PaymentMethod $paymentMethod, ShippingLocation $location): bool
    {
        if (!$paymentMethod->isGloballyActive()) {
            return false;
        }

        // Проверяем, есть ли связь между методом оплаты и локацией (с учетом иерархии)
        $locationIds = array_reverse($location->getAncestorsIds());
        
        foreach ($locationIds as $locId) {
            $tempLocation = ShippingLocation::find($locId);
            if ($tempLocation) {
                $pivot = $tempLocation->paymentMethods()
                    ->where('payment_methods.id', $paymentMethod->id)
                    ->wherePivot('is_active', true)
                    ->first()?->pivot;
                
                if ($pivot) {
                    return true;
                }
            }
        }

        // Если связи нет, метод доступен по умолчанию (fallback), но только если глобально активен
        return $paymentMethod->isGloballyActive();
    }
}
