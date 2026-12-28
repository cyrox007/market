<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Rules\PhoneNumberRule;
use App\Support\PhoneNumber;
use App\Models\Address\Address;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use App\Models\Order\OrderStatus;
use App\Models\Product\Product;
use App\Models\Payment\PaymentMethod;
use App\Models\Shipping\DeliveryHandlingType;
use App\Models\Shipping\ShippingLocation;
use App\Services\Product\ProductRegionRuleService;
use App\Services\Order\CheckoutPriceIdentity;
use App\Services\Shipping\WarehousePickup;
use App\Services\Payment\Contracts\PaymentMethodAvailabilityInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use App\Events\OrderCreated;
use App\Jobs\CancelUnpaidOrderJob;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
use Vanilo\Cart\Facades\Cart;
use Vanilo\Payment\Factories\PaymentFactory;
use Vanilo\Payment\PaymentGateways;
use App\Contracts\Gateway\GatewayLoggerInterface;
use App\Services\Inventory\StockAvailabilityService;
use App\Payment\Gateways\RaiffeisenAcquiringGateway;
use App\Payment\Gateways\RaiffeisenEcomGateway;
use App\Payment\Gateways\SberbankAcquiringGateway;

class OrderController extends Controller
{
    /**
     * Базовый URL витрины для success/fail URL (как в SberbankAcquiringGateway).
     */
    private function resolveFrontendBaseUrl(): string
    {
        $url = rtrim((string) config('app.frontend_url', ''), '/');
        if ($url !== '') {
            return $url;
        }

        return rtrim((string) env('APP_FRONTEND_URL', env('FRONTEND_URL', request()->getSchemeAndHttpHost())), '/');
    }

    public function __construct(
        protected ProductRegionRuleService $regionRuleService,
        protected PaymentMethodAvailabilityInterface $paymentMethodAvailability,
        protected GatewayLoggerInterface $gatewayLog,
        protected StockAvailabilityService $stockAvailabilityService
    ) {
    }

    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        $user = \Illuminate\Support\Facades\Auth::user() ?? $request->user();

        if (!$user) {
            return response()->json(['message' => 'Необходима авторизация'], 401);
        }

        if ($request->hasAny(['view', 'page', 'per_page', 'group'])) {
            $validated = $request->validate([
                'view' => 'sometimes|in:compact', 'page' => 'sometimes|integer|min:1',
                'per_page' => 'sometimes|integer|min:1|max:50', 'group' => 'sometimes|in:active,completed,cancelled',
                'status' => 'sometimes|string|max:100',
            ]);
            $query = Order::where('user_id', $user->id)
                ->withCount('items')
                ->with(['items.product.media', 'items.product.parentProduct.media']);
            if (isset($validated['status'])) { $query->where('status', $validated['status']); }
            if (isset($validated['group'])) {
                $completed = config('customer_orders.completed_statuses');
                $cancelled = config('customer_orders.cancelled_statuses');
                match ($validated['group']) {
                    'completed' => $query->whereIn('status', $completed),
                    'cancelled' => $query->whereIn('status', $cancelled),
                    'active' => $query->where(fn ($q) => $q->whereNotIn('status', [...$completed, ...$cancelled])->orWhereNull('status')),
                };
            }
            $orders = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($validated['per_page'] ?? 10)->withQueryString();
            app(\App\Services\Order\CustomerOrderPresentation::class)->preload($orders->getCollection());
            return \App\Http\Resources\OrderListResource::collection($orders);
        }

        $query = Order::with([
            'items.product',
            'address',
            'statusHistory',
            'region',
            'shippingLocation',
            'shippingMethod.carrier',
            'deliveryHandlingType',
            'additionalServices'
        ])
            ->orderBy('created_at', 'desc')
            ->where('user_id', $user->id);

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->get();
        app(\App\Services\Order\CustomerOrderPresentation::class)->preload($orders);

        return OrderResource::collection($orders);
    }

    public function summary(Request $request): JsonResponse
    {
        $user = Auth::user() ?? $request->user();
        if (! $user) { return response()->json(['message' => 'Необходима авторизация'], 401); }
        $counts = Order::where('user_id', $user->id)->select('status')->selectRaw('COUNT(*) AS count')->groupBy('status')->get();
        $presentation = app(\App\Services\Order\CustomerOrderPresentation::class);
        $result = ['total' => 0, 'active' => 0, 'completed' => 0, 'cancelled' => 0, 'last_order' => null];
        foreach ($counts as $row) {
            $result['total'] += (int) $row->count;
            $result[$presentation->group($row->status)] += (int) $row->count;
        }
        $last = Order::where('user_id', $user->id)
            ->withCount('items')
            ->with(['items.product.media', 'items.product.parentProduct.media'])
            ->orderByDesc('created_at')->orderByDesc('id')->first();
        if ($last) {
            $presentation->preload([$last]);
            $result['last_order'] = (new \App\Http\Resources\OrderListResource($last))->resolve($request);
        }
        return response()->json($result);
    }

    /** Return the same retryable price conflict before or inside order creation.
     * Only the authoritative total and an opaque line identity are public. */
    private function priceChanged(array $pricedItems, ?array $bundle = null, ?float $fulfillmentCost = null): JsonResponse
    {
        $identity = app(CheckoutPriceIdentity::class);

        return response()->json([
            'message' => 'Стоимость товаров или доставки изменилась. Обновите расчёт и подтвердите стоимость.',
            'code' => 'price_changed',
            'subtotal' => $identity->subtotal($pricedItems),
            'pricing_signature' => $identity->signature($pricedItems, $bundle),
            ...($fulfillmentCost !== null ? ['fulfillment_cost' => $fulfillmentCost] : []),
        ], 409)->header('Cache-Control', 'no-store, private');
    }

    private function pickupChanged(): JsonResponse
    {
        return response()->json(['message' => 'Условия самовывоза изменились. Обновите срок и подтвердите заказ.',
            'code' => 'pickup_changed'], 409)->header('Cache-Control', 'no-store, private');
    }

    /** The direct quote contains Eloquent SKU instances from before the lock.
     * Re-read those rows (and their parents) instead of repricing stale models. */
    private function lockedDirectItems(iterable $items): \Illuminate\Support\Collection
    {
        $lines = collect($items);
        $parents = Product::query()->whereIn('id', $lines->map(fn ($item) => $item->buyable->parent_product_id)->filter()->unique())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $products = Product::query()->whereIn('id', $lines->pluck('product_id')->unique())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return $lines->map(static function ($item) use ($parents, $products) {
            $sku = $products->get($item->product_id);
            if (! $sku || $sku->getRawOriginal('state') !== Product::ACTIVE
                || (int) $sku->parent_product_id !== (int) $item->buyable->parent_product_id) {
                throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Товар больше недоступен.']);
            }
            $parent = $parents->get($sku->parent_product_id);
            if ($sku->parent_product_id && (! $parent || $parent->getRawOriginal('state') !== Product::ACTIVE)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Вариант товара больше недоступен.']);
            }
            $sku->setRelation('parentProduct', $parent);

            return (object) ['product_id' => $sku->id, 'quantity' => $item->quantity, 'buyable' => $sku];
        });
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->exists('prepared_offer_id')) {
            return app(\App\Services\Order\PreparedOfferCheckout::class)->withoutCartReservations(fn()=>$this->storeOrder($request));
        }
        return $this->storeOrder($request);
    }

    /** Internal entry point only; no new HTTP route, no browser cart/session. */
    public function storeForTelegram(Request $request, \App\Models\TelegramDialogue $dialogue, \Vanilo\Cart\Contracts\Cart $cart, array $consents, string $fulfillmentSignature): JsonResponse
    {
        try {
            if (DB::transactionLevel() === 0 || request() !== $request || $request->hasSession() || $request->user() !== null
                || ! $request->attributes->has('pricing_customer') || $request->attributes->get('pricing_customer') !== null
                || $request->attributes->get('private_offer_line_hashes') !== []
                || ! $cart instanceof \Illuminate\Database\Eloquent\Model || ! $cart->exists) {
                throw new \LogicException('Missing internal Telegram checkout context.');
            }
            $locked = \App\Models\TelegramDialogue::whereKey($dialogue->getKey())->lockForUpdate()->firstOrFail();
            $owner = $request->attributes->get('cart_reservation_owner');
            if (! is_string($owner) || ! preg_match('/^[a-f0-9]{64}$/D', $owner) || ! is_string($locked->reservation_owner)
                || ! hash_equals($locked->reservation_owner, $owner) || $locked->cart_id !== (int) $cart->getKey()
                || $locked->revision !== $dialogue->revision || $locked->bot_id !== $dialogue->bot_id || $locked->chat_id !== $dialogue->chat_id
                || $locked->profile !== $dialogue->profile) {
                throw new \LogicException('Telegram checkout subject mismatch.');
            }
            $freshCart = \Vanilo\Cart\Models\CartProxy::query()->whereKey($locked->cart_id)->whereNull('user_id')->where('state', 'active')->lockForUpdate()->firstOrFail();
            $region = ShippingLocation::query()->whereKey($locked->region_id)->where('type', 'region')->where('is_active', true)->lockForUpdate()->firstOrFail();
            if ((int) $request->input('region_id') !== $region->id || ! preg_match('/^[a-f0-9]{64}$/D', $fulfillmentSignature)
                || $request->input('expected_fulfillment_signature') !== $fulfillmentSignature) {
                throw new \LogicException('Telegram checkout selection mismatch.');
            }
            $items = $freshCart->items()->lockForUpdate()->get();
            $skuIds = $items->pluck('product_id')->unique();
            $skus = Product::query()->whereIn('id', $skuIds)->orderBy('id')->lockForUpdate()->get();
            Product::query()->whereIn('id', $skus->pluck('parent_product_id')->filter()->unique())->orderBy('id')->lockForUpdate()->get();
            if ($items->contains(fn ($item) => filled(($item->configuration ?? [])['private_offer_hash'] ?? null))
                || Product::query()->catalogItems()->soldSeparately()->whereIn('id', $skuIds)->lockForUpdate()->get(['id'])->count() !== $skuIds->count()) {
                return response()->json(['message' => 'Товары корзины изменились.'], 409);
            }
            $freshCart->setRelation('items', $items);
            $current = app(\App\Services\Telegram\TelegramLegalTerms::class)->current();
            if (! $current || collect($current)->contains(fn ($value, $key) => ($consents[$key] ?? null) !== $value) || ($consents['offer'] ?? null) !== true
                || ($consents['personal_data'] ?? null) !== true || $request->input('accept_offer') !== true || $request->input('accept_personal_data') !== true) {
                return response()->json(['message' => 'Необходимо подтвердить актуальные условия заказа.'], 409);
            }
            // Evidence was produced by the internal dialog, not the public input.
            $times = [];
            foreach (['personal_data_accepted_at', 'accepted_at'] as $name) {
                $value = $consents[$name] ?? null;
                if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
                    return response()->json(['message' => 'Некорректное подтверждение условий заказа.'], 422);
                }
                $times[$name] = \Illuminate\Support\Carbon::parse($value);
            }
            if ($times['personal_data_accepted_at']->gt($times['accepted_at']) || $times['accepted_at']->gt(now()->addSeconds(5))
                || $times['personal_data_accepted_at']->lt($locked->created_at->copy()->subSecond())) {
                return response()->json(['message' => 'Некорректное подтверждение условий заказа.'], 422);
            }
            $evidence = $current + ['personal_data_accepted_at' => $consents['personal_data_accepted_at'], 'accepted_at' => $consents['accepted_at'], 'offer' => true, 'personal_data' => true];

            return $this->storeOrder($request, $freshCart, $evidence, $fulfillmentSignature, $locked);
        } catch (\Throwable $failure) {
            Log::warning('Telegram checkout context rejected.', ['failure_type' => $failure::class]);
            return response()->json(['message' => 'Не удалось подтвердить корзину и условия заказа.'], 422);
        }
    }

    private function storeOrder(Request $request, ?\Vanilo\Cart\Contracts\Cart $telegramCart = null, ?array $telegramConsents = null, ?string $telegramFulfillmentSignature = null, ?\App\Models\TelegramDialogue $telegramDialogue = null): JsonResponse
    {
        $telegram = $telegramCart !== null;
        $previousStockPrecheck = $request->attributes->get('checkout_stock_precheck');
        $hadStockPrecheck = $request->attributes->has('checkout_stock_precheck');
        // Preflight quotes must not lock stock before the authoritative SKU locks.
        // The final reservation checks current quantity under lock before payment.
        $request->attributes->set('checkout_stock_precheck', true);
        try {
            if ($telegram) {
                $request->validate([
                    'prepared_offer_id'=>'prohibited', 'items' => 'prohibited', 'bundle_id' => 'prohibited', 'primary_sku_id' => 'prohibited', 'bundle_quantity' => 'prohibited',
                    'region_id' => 'required|integer', 'address_id' => 'prohibited', 'marketing_opt_in' => 'prohibited',
                    'payment_method' => 'required|in:cash', 'accept_offer' => 'required|accepted', 'accept_personal_data' => 'required|accepted',
                    'expected_subtotal' => 'required|numeric|min:0', 'expected_fulfillment_cost' => 'required|numeric|min:0',
                    'expected_pricing_signature' => ['required','string','regex:/^[a-f0-9]{64}$/D'],
                    'expected_fulfillment_signature' => ['required','string','regex:/^[a-f0-9]{64}$/D'],
                ]);
            }
            $preparedCheckout = $request->exists('prepared_offer_id');
            if ($preparedCheckout) $request->validate([
                'prepared_offer_id'=>'required|integer|min:1','items'=>'prohibited','bundle_id'=>'prohibited','primary_sku_id'=>'prohibited','bundle_quantity'=>'prohibited','price'=>'prohibited','offer_items'=>'prohibited',
                'accept_offer'=>'required|accepted','accept_personal_data'=>'required|accepted',
                'expected_subtotal'=>'required|numeric|min:0','expected_fulfillment_cost'=>'required|numeric|min:0',
                'expected_pricing_signature'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            ]);
            $directCheckout = $preparedCheckout || $request->exists('items');
            if ($directCheckout && !$preparedCheckout) {
                $request->validate([
                    'items' => 'required|array|min:1|max:30',
                    'bundle_id' => 'sometimes|integer',
                    'primary_sku_id' => 'nullable|integer',
                    'bundle_quantity' => 'required_with:bundle_id|integer|min:1|max:1000',
                    'items.*.product_id' => 'required|integer',
                    'items.*.variant_id' => 'nullable|integer',
                    'items.*.quantity' => 'required|integer|min:1|max:1000',
                    'accept_offer' => 'required|accepted',
                    'accept_personal_data' => 'required|accepted',
                ]);
            }
            if ($directCheckout && !$preparedCheckout && ! $request->filled('bundle_id') && count($request->input('items', [])) !== 1) {
                throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Отдельно можно оформить только один товар.']);
            }
            if (! $directCheckout && ($telegram ? $telegramCart->getItems()->isEmpty() : Cart::isEmpty())) {
                return response()->json([
                    'message' => 'Корзина пуста',
                ], 422);
            }

            // Обрабатываем адрес если передан как JSON строка в query параметре
            $requestData = $request->all();
            if (isset($requestData['address']) && is_string($requestData['address'])) {
                $decodedAddress = json_decode($requestData['address'], true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decodedAddress)) {
                    $requestData['address'] = $decodedAddress;
                    $request->merge($requestData);
                }
            }

            // Тем же нормализатором, что и телефон пользователя — чтобы 1С сопоставлял заказ с юзером по единому формату.
            $request->merge(['contact_phone' => PhoneNumber::normalize($request->input('contact_phone'))]);

            $validated = $request->validate([
                'contact_name' => 'required|string|max:255',
                'expected_subtotal' => 'nullable|numeric|min:0',
                'expected_pricing_signature' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
                'expected_fulfillment_cost' => 'nullable|numeric|min:0',
                'expected_pickup_signature' => ['nullable', 'prohibited_unless:delivery_type,pickup', 'string', 'regex:/^[a-f0-9]{64}$/D'],
                'contact_phone' => ['required', new PhoneNumberRule],
                'contact_email' => 'required|email|max:255',
                'marketing_opt_in' => 'sometimes|boolean',
                'payment_method' => [
                    'required',
                    'string',
                    function ($attribute, $value, $fail) {
                        if (!PaymentMethod::where('code', $value)->active()->exists()) {
                            $fail('Выбранный метод оплаты недоступен.');
                        }
                    },
                ],
                'delivery_type' => 'required|in:delivery,pickup',
                'pickup_directory_external_id' => 'required_if:delivery_type,pickup|nullable|string|max:128',

                // Поля для новой системы доставки (сохраняем даже для pickup для информации)
                'shipping_location_id' => 'prohibited',
                'region_id' => 'nullable|exists:shipping_locations,id',
                'shipping_method_id' => 'prohibited',
                'delivery_handling_type_id' => 'nullable|exists:delivery_handling_types,id',
                'delivery_floor' => 'nullable|integer|min:1|max:20',
                'requires_assembly' => 'nullable|boolean',
                'additional_services' => 'nullable|array',
                'additional_services.*.id' => 'required|exists:additional_services,id',
                'additional_services.*.price' => 'prohibited',

                // No bookable delivery calendar exists. Do not accept customer-selected
                // dates/times as confirmed appointments.
                'delivery_date' => 'prohibited',
                'delivery_time' => 'prohibited',
                'address_id' => 'prohibited_if:delivery_type,pickup|nullable|exists:user_addresses,id',
                'directory_external_id' => 'prohibited_if:delivery_type,pickup|nullable|string|max:128',
                'warehouse_id' => 'required_if:delivery_type,pickup|nullable|integer|exists:warehouses,id',
                'store_id' => 'nullable|integer|exists:stores,id',
                'delivery_details' => 'prohibited_if:delivery_type,pickup|nullable|array',
                'delivery_details.apartment' => 'nullable|string|max:100',
                'delivery_details.room' => 'nullable|string|max:100',
                'delivery_details.entrance' => 'nullable|string|max:100',
                'delivery_details.floor' => 'nullable|string|max:100',
                'delivery_details.intercom' => 'nullable|string|max:100',
                'delivery_cost' => 'prohibited',
                'assembly_cost' => 'prohibited',
                'comment' => 'nullable|string|max:1000',

                // Адрес доставки (может быть передан для любого типа доставки)
                'address' => 'prohibited',
                'address.city' => 'required_with:address|string|max:255',
                'address.street' => 'required_with:address|string|max:255',
                'address.house' => 'required_with:address|string|max:255',
                'address.apartment' => 'nullable|string|max:255',
                'address.entrance' => 'nullable|string|max:255',
            ]);

            $savedDestination = null;
            if (!empty($validated['address_id'])) {
                if (!$request->user()) {
                    return response()->json(['message' => 'Для использования адреса профиля войдите в аккаунт.'], 401);
                }
                $savedDestination = Address::where('user_id', $request->user()->id)->findOrFail($validated['address_id']);
            }
            if ($savedDestination && filled($validated['directory_external_id'] ?? null)
                && $savedDestination->directory_external_id !== $validated['directory_external_id']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['address_id' => 'Адрес профиля не совпадает с выбранным зданием.']);
            }
            $directoryId = $savedDestination ? $savedDestination->directory_external_id : ($validated['directory_external_id'] ?? null);
            $directoryDelivery = $validated['delivery_type'] === 'delivery' && filled($directoryId);
            $warehousePickup = $validated['delivery_type'] === 'pickup' && ! empty($validated['warehouse_id']);
            $warehouseQuote = null;
            if ($directoryDelivery && !empty($validated['address'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['delivery' => 'Для тарифа склада адрес задаётся справочником.']);
            }

            if ($validated['delivery_type'] === 'delivery' && ! $directoryDelivery) {
                throw \Illuminate\Validation\ValidationException::withMessages(['directory_external_id' => 'Выберите здание из адресного справочника для расчёта доставки со склада.']);
            }
            if ($validated['delivery_type'] === 'delivery' && ! empty($validated['store_id'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['store_id' => 'Магазин выбирается только для самовывоза.']);
            }

            $region = isset($validated['region_id']) ? ShippingLocation::where('id',$validated['region_id'])->where('is_active',true)->first() : null;
            $prepared = $preparedCheckout ? app(\App\Services\Order\PreparedOfferCheckout::class)->quote((int)$request->input('prepared_offer_id'),$region) : null;
            $bundleComposition = null;
            if ($directCheckout && $request->filled('bundle_id')) {
                $bundleComposition = app(\App\Services\Product\SellableBundle::class)->composition(
                    (int) $request->input('bundle_id'),
                    $request->filled('primary_sku_id') ? (int) $request->input('primary_sku_id') : null,
                    (int) $request->input('bundle_quantity')
                );
                app(\App\Services\Product\SellableBundle::class)->assertMatches($bundleComposition, $request->input('items'));
            }
            $cartItems = $preparedCheckout ? $prepared['physical'] : ($directCheckout
                ? app(\App\Services\Order\DirectCheckout::class)->items($request->input('items'))
                : app(\App\Services\Product\CartFulfillment::class)->expand($telegram ? $telegramCart->getItems() : Cart::getItems()));
            if ($warehousePickup) {
                if (! empty($validated['additional_services']) || ! empty($validated['requires_assembly']) || ! empty($validated['delivery_handling_type_id'])) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['services' => 'Услуги доставки недоступны в расчёте самовывоза.']);
                }
                $pickup = app(WarehousePickup::class);
                try {
                    $pickupPoint = $pickup->customerPoint($validated['pickup_directory_external_id']);
                } catch (\RuntimeException $error) {
                    if (! $telegram) { report($error); }
                    return response()->json(['message' => 'Адресный справочник временно недоступен.', 'code' => 'address_directory_unavailable', 'availability_confirmed' => false], 503);
                }
                try {
                    $warehouseQuote = ['selected' => $pickup->select(
                        (int) $validated['warehouse_id'],
                        isset($validated['store_id']) ? (int) $validated['store_id'] : null,
                        app(\App\Services\Shipping\WarehouseDeliveryQuote::class)->cartLines($cartItems),
                        $pickupPoint,
                    )];
                } catch (\Illuminate\Validation\ValidationException $error) {
                    if (isset($validated['expected_pickup_signature']) && isset($error->errors()['warehouse_id'])) {
                        return $this->pickupChanged();
                    }
                    throw $error;
                }
                // New clients bind the displayed date to the exact selected
                // point. Old clients still receive a fresh server snapshot.
                if (! empty($warehouseQuote['selected']['requires_source_confirmation'])
                    && ($telegram || empty($validated['expected_pickup_signature']))) {
                    return $this->pickupChanged();
                }
                if (isset($validated['expected_pickup_signature'])
                    && ! hash_equals($warehouseQuote['selected']['pickup_signature'], $validated['expected_pickup_signature'])) {
                    return $this->pickupChanged();
                }
            }
            if ($bundleComposition === null) {
                foreach ($cartItems as $line) {
                    $sku = $line->buyable ?? Product::findOrFail($line->product_id);
                    if (($sku->is_sellable_bundle || $sku->parentProduct?->is_sellable_bundle)
                        && ! isset(($line->configuration ?? [])['bundle_composition'])) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Комплект необходимо оформить целиком.']);
                    }
                    if ($sku->isSoldOnlyInBundle() && ! isset(($line->configuration ?? [])['bundle_composition'])) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['items' => 'Товар «'.$sku->name.'» продаётся только в составе комплекта.']);
                    }
                }
            }
            // The browser confirms the server amount and (new clients) exact composition.
            // Legacy clients retain the amount-only contract; NULL is not confirmation.
            $identity = app(CheckoutPriceIdentity::class);
            $pricedItems = $preparedCheckout ? $prepared['priced'] : app(\App\Services\Product\CartFulfillment::class)->pricedItems($cartItems, $region, $bundleComposition);
            $subtotal = $identity->subtotal($pricedItems);
            $pricingSignature = $identity->signature($pricedItems, $bundleComposition);
            if ((collect($pricedItems)->contains('expired_offer', true)
                    && ! isset($validated['expected_subtotal']) && ! isset($validated['expected_pricing_signature']))
                || (isset($validated['expected_subtotal']) && abs((float) $validated['expected_subtotal'] - $subtotal) >= 0.005)
                || (isset($validated['expected_pricing_signature']) && ! hash_equals($pricingSignature, $validated['expected_pricing_signature']))) {
                return $this->priceChanged($pricedItems, $bundleComposition);
            }
            if ($directoryDelivery) {
                $quotes = app(\App\Services\Shipping\WarehouseDeliveryQuote::class);
                try {
                    $warehouseQuote = $quotes->calculate($directoryId, $quotes->cartLines($cartItems), $region, array_merge($validated, [
                        '_cart_subtotal' => $subtotal,
                        'allow_multi_warehouse' => ! $telegram,
                        'allow_component_backorder' => $bundleComposition !== null,
                        '_priced_unit_prices' => app(\App\Services\Product\BundlePricing::class)->unitPrices($pricedItems),
                    ]));
                } catch (\RuntimeException $error) {
                    if (! $telegram) { report($error); }
                    return response()->json(['message' => 'Не удалось проверить адрес и тариф доставки. Повторите позже.', 'code' => 'delivery_quote_unavailable', 'availability_confirmed' => false], 503);
                }
                if (!$warehouseQuote['available']) {
                    return response()->json(['message' => $warehouseQuote['reason'], 'available' => false], 422);
                }
            }
            $user = $request->user();
            $guestCheckout = $user === null;

            // Проверка и расчет доставки для delivery
            $deliveryCost = 0;
            $assemblyCost = 0;
            $shippingLocation = null;
            $shippingMethod = null;
            $deliveryHandlingType = null;
            $deliveryDaysMin = null;
            $deliveryDaysMax = null;
            $deliveryBasePrice = null;
            $deliveryFreeThreshold = null;

            if ($directoryDelivery || $warehousePickup) {
                if ($directoryDelivery && isset($validated['delivery_handling_type_id'])) {
                    $deliveryHandlingType = DeliveryHandlingType::find($validated['delivery_handling_type_id']);
                }
                $selected = $warehouseQuote['selected'];
                $deliveryCost = $selected['delivery_cost'];
                $assemblyCost = $selected['assembly_cost'];
                $deliveryDaysMin = $selected['delivery_days_min'];
                $deliveryDaysMax = $selected['delivery_days_max'];
                $deliveryBasePrice = $selected['base_price'];
                $deliveryFreeThreshold = $selected['free_delivery_threshold'] ?? null;
            }

            $addressId = $validated['address_id'] ?? null;
            $addressSnapshot = null;
            if ($directoryDelivery) {
                $addressSnapshot = $savedDestination?->full_address ?? $warehouseQuote['address']['address_snapshot']['label'];
                $warehouseQuote['selected']['address_directory'] = app(\App\Services\Address\FulfillmentAddress::class)->snapshot(
                    $warehouseQuote['address']['address_snapshot'],
                    $savedDestination ? $savedDestination->only(['apartment', 'room', 'entrance', 'floor', 'intercom', 'comment']) : ($validated['delivery_details'] ?? [])
                );
            } elseif ($warehousePickup) {
                $addressSnapshot = $warehouseQuote['selected']['address_directory']['label'] ?? $warehouseQuote['selected']['address'] ?? null;
            }

            $finalDeliveryCost = $deliveryCost;
            $finalAssemblyCost = $assemblyCost;
            $fulfillmentCost = round($finalDeliveryCost + $finalAssemblyCost
                + (float) ($warehouseQuote['selected']['additional_services_cost'] ?? 0), 2);
            if (isset($validated['expected_fulfillment_cost']) && abs((float) $validated['expected_fulfillment_cost'] - $fulfillmentCost) >= 0.005) {
                return $this->priceChanged($pricedItems, $bundleComposition, $fulfillmentCost);
            }

            if ($telegram && (! empty($warehouseQuote['selected']['warehouse_allocations']) || ! hash_equals($telegramFulfillmentSignature,
                \App\Services\Telegram\TelegramFulfillmentIdentity::signature($warehouseQuote['selected'], $validated)))) {
                return response()->json(['message' => 'Условия получения изменились. Пересчитайте заказ.', 'code' => 'fulfillment_changed'], 409);
            }

            $paymentMethodModel = PaymentMethod::where('code', $validated['payment_method'])->first();
            if (!$paymentMethodModel || ($telegram && (! $region || $paymentMethodModel->gateway !== 'manual' || ! $paymentMethodModel->isGloballyActive()
                || ! $this->paymentMethodAvailability->getAvailablePaymentMethods($region)->contains('id', $paymentMethodModel->id)))) {
                return response()->json(['message' => 'Выбранный метод оплаты недоступен.'], 422);
            }

            $crossSourcePickup = $warehousePickup && ! empty($warehouseQuote['selected']['requires_source_confirmation']);
            if ($crossSourcePickup && ($paymentMethodModel->gateway !== 'manual'
                || ! $paymentMethodModel->isGloballyActive()
                || ! $this->paymentMethodAvailability->getAvailablePaymentMethods($region)->contains('id', $paymentMethodModel->id))) {
                return response()->json(['message' => 'Самовывоз после перемещения: доступна только оплата при получении.'], 422);
            }
            // Онлайн-оплата → ожидание оплаты; самовывоз/другие способы → сразу принят
            $isOnlinePayment = in_array((string) $paymentMethodModel->gateway, ['raiffeisen_acquiring', 'raiffeisen_ecom', 'sberbank_acquiring'], true);
            $initialStatus = OrderStatus::MANAGER_PROCESSING;

            $gatewayClientConfig = null;
            $guestToken = $telegram ? null : bin2hex(random_bytes(32));

            $request->attributes->remove('checkout_stock_precheck');
            DB::beginTransaction();
            try {
                if ($crossSourcePickup) {
                    $paymentMethodModel = PaymentMethod::whereKey($paymentMethodModel->id)->lockForUpdate()->first();
                    if (! $paymentMethodModel || $paymentMethodModel->gateway !== 'manual' || ! $paymentMethodModel->isGloballyActive()
                        || ! $this->paymentMethodAvailability->getAvailablePaymentMethods($region, true)->contains('id', $paymentMethodModel->id)) {
                        DB::rollBack();
                        return response()->json(['message' => 'Оплата при получении недоступна.'], 409);
                    }
                }
                if ($telegram) {
                    $paymentMethodModel = PaymentMethod::where('code', 'cash')->lockForUpdate()->first();
                    if (! $paymentMethodModel || $paymentMethodModel->gateway !== 'manual' || ! $paymentMethodModel->isGloballyActive()
                        || ! $this->paymentMethodAvailability->getAvailablePaymentMethods($region, true)->contains('id', $paymentMethodModel->id)) {
                        DB::rollBack();
                        return response()->json(['message' => 'Оплата при получении недоступна.'], 409);
                    }
                }
                // Match address-book lock ordering before creating an order/address
                // with a user FK, so parallel checkout and profile writes serialize.
                if ($directoryDelivery && ! $savedDestination && $user) {
                    User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                }
                // CheckoutIdempotency already owns an outer transaction. The pricing
                // service must explicitly use current reads here, not its preceding
                // consistent snapshot under MySQL REPEATABLE READ.
                $attributes = $request->attributes;
                $previousLock = $attributes->get('pricing_checkout_lock');
                $hadLock = $attributes->has('pricing_checkout_lock');
                $attributes->set('pricing_checkout_lock', true);
                try {
                    $lockedComposition = $bundleComposition;
                    if ($bundleComposition !== null) {
                        $lockedComposition = app(\App\Services\Product\SellableBundle::class)->composition(
                            $bundleComposition['bundle_id'], $bundleComposition['primary_sku_id'], $bundleComposition['bundle_quantity']
                        );
                        app(\App\Services\Product\SellableBundle::class)->assertMatches($lockedComposition, $bundleComposition['items']);
                    }
                    $lockedPrepared = $preparedCheckout ? app(\App\Services\Order\PreparedOfferCheckout::class)->quote((int)$request->input('prepared_offer_id'),$region,true) : null;
                    $lockedItems = $preparedCheckout ? $lockedPrepared['physical'] : ($directCheckout
                        ? $this->lockedDirectItems($cartItems)
                        : ($telegram ? $telegramCart : Cart::model())->items()->lockForUpdate()->get());
                    $lockedPrices = $preparedCheckout ? $lockedPrepared['priced'] : app(\App\Services\Product\CartFulfillment::class)->pricedItems($lockedItems, $region, $lockedComposition);
                    if (! hash_equals($pricingSignature, $identity->signature($lockedPrices, $lockedComposition))) {
                        DB::rollBack();
                        return $this->priceChanged($lockedPrices, $lockedComposition);
                    }
                    // The monetary identities match; persist the fresh diagnostic
                    // snapshot, not potentially outdated rule/ordinary-price details.
                    $pricedItems = $lockedPrices;
                    $cartItems = $lockedItems;
                    $bundleComposition = $lockedComposition;
                } finally {
                    if ($hadLock) { $attributes->set('pricing_checkout_lock', $previousLock); }
                    else { $attributes->remove('pricing_checkout_lock'); }
                }
                $bundleSnapshot = $bundleComposition === null ? app(\App\Services\Product\CartFulfillment::class)->snapshot($cartItems, $pricedItems) : [
                    'bundle_id' => $bundleComposition['bundle_id'],
                    'primary_sku_id' => $bundleComposition['primary_sku_id'],
                    'bundle_quantity' => $bundleComposition['bundle_quantity'],
                    'components' => collect($bundleComposition['components'])->map(function (array $component) use ($pricedItems, $bundleComposition): array {
                        $priced = collect($pricedItems)->where('product_id', $component['product_id']);
                        $quantity = $priced->sum('quantity');
                        $total = round($priced->sum(fn ($row) => $row['price'] * $row['quantity']), 2);
                        return [...$component, 'unit_price' => $total / $quantity, 'quantity' => $quantity, 'total' => $total,
                            'price_allocations' => $priced->map(fn ($row) => ['quantity' => $row['quantity'], 'unit_price' => $row['price']])->values()->all()];
                    })->all(),
                ];
                $order = Order::make([
                    'user_id' => $user?->id,
                    'bundle_snapshot' => $bundleSnapshot,
                    'guest_checkout' => $guestCheckout,
                    'status' => $initialStatus->value,
                    'cooling_until' => now()->addMinutes(60),
                    'integration_state' => 'cooling',
                    'guest_token_hash' => $guestToken === null ? null : hash('sha256', $guestToken),
                    'subtotal' => 0, // Будет пересчитано ниже
                    'delivery_cost' => $finalDeliveryCost,
                    'assembly_cost' => $finalAssemblyCost,
                    'payment_method' => $validated['payment_method'],
                    'delivery_type' => $validated['delivery_type'],
                    'delivery_date' => null,
                    'delivery_time' => null,
                    'contact_name' => $validated['contact_name'],
                    'contact_phone' => $validated['contact_phone'],
                    'contact_email' => $validated['contact_email'],
                    'address_id' => $addressId,
                    'address_snapshot' => $addressSnapshot,
                    'fulfillment_snapshot' => $directoryDelivery || $warehousePickup ? $warehouseQuote['selected'] : null,
                    'comment' => $validated['comment'] ?? null,
                    // Новые поля для системы доставки (сохраняем для обоих типов, если указаны)
                    'shipping_location_id' => $shippingLocation?->id,
                    'region_id' => $region?->id, // Сохраняем регион для применения правил корзины
                    'shipping_method_id' => $shippingMethod?->id,
                    'delivery_handling_type_id' => $deliveryHandlingType?->id,
                    'delivery_floor' => $validated['delivery_floor'] ?? null,
                    'requires_assembly' => $directoryDelivery ? $warehouseQuote['selected']['requires_assembly'] : false,
                    // Данные о доставке из конфигурации метода доставки
                    'delivery_days_min' => $deliveryDaysMin ?? null,
                    'delivery_days_max' => $deliveryDaysMax ?? null,
                    'delivery_base_price' => $deliveryBasePrice ?? null,
                    'delivery_free_threshold' => $deliveryFreeThreshold ?? null,
                ]);
                if ($telegram) { $order->source = 'telegram'; }
                $order->save();

            if ($directoryDelivery && !$addressId) {
                $address = Address::create(array_merge($warehouseQuote['address'], $validated['delivery_details'] ?? [], [
                    'user_id' => $user?->id, 'title' => 'Адрес доставки', 'is_default' => false,
                ]));
                if ($user) {
                    app(\App\Services\Address\DefaultAddressManager::class)->ensure($user);
                }
                $order->update(['address_id' => $address->id, 'address_snapshot' => $address->full_address]);
            }
            if ($directoryDelivery || $warehousePickup) {
                try {
                    app(\App\Services\Shipping\WarehouseOrderStock::class)->reserve($order);
                } catch (\Illuminate\Validation\ValidationException $error) {
                    // Existing reservation re-checks locked warehouse and profile fingerprints.
                    // A concurrently edited tariff invalidates the displayed quote; don't expose
                    // the obsolete fee. Stock/invalid-selection errors retain their own contract.
                    if (! empty($error->errors()['pickup_ready'])) {
                        DB::rollBack();
                        return $this->pickupChanged();
                    }
                    $staleConditions = array_intersect($error->errors()['delivery'] ?? [], [
                        'Условия доставки изменились. Пересчитайте заказ.',
                        'Параметры склада изменились. Пересчитайте заказ.',
                        'Условия доставки с одного из складов изменились.',
                    ]);
                    if ($staleConditions !== []) {
                        DB::rollBack();
                        return $this->priceChanged($pricedItems, $bundleComposition);
                    }
                    throw $error;
                }
            }

            $calculatedSubtotal = 0;
            foreach ($pricedItems as $line) {
                $product = Product::with('parentProduct')->findOrFail($line['product_id']);
                $price = $line['price'];
                $lineTotal = $price * $line['quantity'];
                OrderItem::create([
                    'order_id' => $order->id, 'product_id' => $product->id,
                    'quantity' => $line['quantity'], 'price' => $price, 'total' => $lineTotal,
                    'pricing_snapshot' => $bundleComposition !== null
                        ? [...$line['pricing_snapshot'], 'bundle' => [
                            'bundle_id' => $bundleComposition['bundle_id'],
                            'primary_sku_id' => $bundleComposition['primary_sku_id'],
                            'bundle_quantity' => $bundleComposition['bundle_quantity'],
                        ]] : $line['pricing_snapshot'],
                ]);
                $calculatedSubtotal += $lineTotal;
            }

            $additionalServicesTotal = 0;
            if ($directoryDelivery) {
                foreach ($warehouseQuote['selected']['additional_services'] as $service) {
                    $order->additionalServices()->attach($service['id'], ['service_name' => $service['name'],
                        'price' => $service['price'], 'price_type' => $service['price_type'], 'icon' => $service['icon']]);
                    $additionalServicesTotal += $service['price'];
                }
            }

            // Обновляем subtotal и пересчитываем total (включая дополнительные услуги)
            $order->subtotal = $calculatedSubtotal;
            $order->total = $calculatedSubtotal + $finalDeliveryCost + $finalAssemblyCost + $additionalServicesTotal;
            $order->save();
            $order->sealCheckout($telegramConsents);

            $order->statusHistory()->create([
                'status' => $initialStatus->value,
                'comment' => 'Заказ создан.',
                'user_id' => $user?->id,
            ]);

            // Инициация платежа ДОЛЖНА происходить до коммита/событий:
            // если банк недоступен — не создаём заказ (пользователь нажимает "оплатить" ещё раз).
            if (! $telegram && $paymentMethodModel->gateway && PaymentGateways::getClass($paymentMethodModel->gateway)) {
                $payment = PaymentFactory::createFromPayable($order, $paymentMethodModel);
                $this->gatewayLog->log(
                    $paymentMethodModel->gateway,
                    'payment_initiated',
                    'Создан платёж по заказу ' . $order->number . ', сумма ' . (float) $order->total . ' ₽',
                    [
                        'order_id' => $order->id,
                        'order_number' => $order->number,
                        'amount' => (float) $order->total,
                        'contact_email' => $order->contact_email,
                        'contact_name' => $order->contact_name,
                    ],
                    $order,
                    'payment',
                    'info'
                );

                $gateway = $paymentMethodModel->getGateway();
                if ($gateway instanceof RaiffeisenAcquiringGateway) {
                    $gatewayClientConfig = $gateway->getClientConfig($paymentMethodModel);
                }
                if ($gateway instanceof RaiffeisenEcomGateway) {
                    $gatewayClientConfig = $gateway->getClientConfig($paymentMethodModel, $order);
                }
                // Sber registration is performed by CheckoutIdempotency only AFTER
                // the order, payment intent and replay response have committed.
                if ($gateway instanceof SberbankAcquiringGateway) {
                    app(\App\Services\Payment\SberbankPaymentAttempts::class)->prepare($order, $payment);
                }
            }

            if ($isOnlinePayment && $paymentMethodModel->gateway !== 'sberbank_acquiring' && !$gatewayClientConfig) {
                throw new \RuntimeException('payment_init_failed');
            }

            if ($telegram) { app(\App\Services\Telegram\TelegramOrderChannel::class)->bind($order, $telegramDialogue); }
            $customerFacts = app(\App\Services\CustomerNotifications\OrderFacts::class);
            $customerMailManaged = $customerFacts->manageMail($customerFacts->created($order), $order, 'created');
            $orderIdForSession = (int) $order->id;
            $staffEvent = app(\App\Services\StaffNotifications\StaffNotifications::class)->register(
                \App\Services\StaffNotifications\NewOrderEvent::CODE, (string) $orderIdForSession, ['order_id' => $orderIdForSession]
            );
            $staffEventId = $staffEvent->id;
            DB::afterCommit(function () use ($staffEventId): void {
                try {
                    \App\Jobs\ProcessStaffNotificationEvent::dispatch($staffEventId);
                } catch (\Throwable $failure) {
                    // Заказ уже зафиксирован; незавершённое событие подберёт штатное восстановление N01.
                    // Безопасная причина только на исключительном пути, без запроса при успешном checkout.
                    app(\App\Services\StaffNotifications\StaffNotifications::class)->recordEventQueueFailure($staffEventId);
                    logger()->warning('Не удалось поставить служебное событие в очередь', [
                        'id' => $staffEventId, 'failure_type' => $failure::class,
                    ]);
                }
            });
            if ($order->user_id === null && ($validated['marketing_opt_in'] ?? false)) {
                DB::afterCommit(function () use ($order): void {
                    try { app(\App\Services\Newsletter\GuestConsent::class)->request($order->contact_email, 'checkout'); }
                    catch (\Throwable $failure) { logger()->warning('Не удалось зарегистрировать необязательное согласие покупателя', ['order_id' => $order->id, 'failure_type' => $failure::class]); }
                });
            }
            DB::afterCommit(function () use ($orderIdForSession, $initialStatus, $customerMailManaged) {
                // Событие создания заказа (уменьшение остатков и т.д.) — только после коммита.
                $freshOrder = Order::with(['items.product'])->find($orderIdForSession);
                if ($freshOrder) {
                    event(new OrderCreated($freshOrder, $customerMailManaged));
                }

                if ($initialStatus === OrderStatus::AWAITING_PAYMENT) {
                    $delayMinutes = (int) config('orders.unpaid_auto_cancel_minutes', 10);
                    CancelUnpaidOrderJob::dispatch($orderIdForSession)
                        ->delay(Carbon::now()->addMinutes($delayMinutes));
                }
            });

            DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();

                if ($e instanceof \RuntimeException && $e->getMessage() === 'payment_init_failed') {
                    return response()->json([
                        'message' => 'Онлайн-оплата временно недоступна. Пожалуйста, нажмите «Оформить заказ» ещё раз через минуту.',
                    ], 503);
                }

                throw $e;
            }

            if ($telegram) {
                $telegramCart->clear();
                app(\App\Services\Inventory\CartStockReservations::class)->release();
                return response()->json(['order' => ['id' => (int) $order->id, 'number' => $order->number], 'message' => 'Заказ успешно создан'], 201);
            }
            if (! $directCheckout) {
                Cart::clear();
            }

            if (! Auth::guard('web')->check() && ! $request->user()) {
                session(['last_created_order_id' => $order->id]);
            }

            $responseData = [
                'guest_order_token' => $guestToken,
                'order' => new OrderResource($order->load([
                    'items.product.taxons',
                    'address',
                    'statusHistory.user',
                    'shippingLocation',
                    'shippingMethod.carrier',
                    'deliveryHandlingType',
                    'additionalServices'
                ])),
                'message' => 'Заказ успешно создан',
            ];
            if ($gatewayClientConfig !== null) {
                $responseData['gateway_client_config'] = $gatewayClientConfig;
            }

            return response()->json($responseData, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'Ошибка валидации',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'message' => 'Не найдена необходимая запись',
                ...($telegram ? [] : ['error' => $e->getMessage()]),
            ], 404);
        } catch (\Exception $e) {
            if ($request->exists('prepared_offer_id') && $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                return response()->json(['message'=>'Предложение больше недоступно.'], $e->getStatusCode())->header('Cache-Control','no-store, private');
            }
            if ($telegram) {
                Log::warning('Telegram order creation failed.', ['failure_type' => $e::class]);
                return response()->json(['message' => 'Ошибка при создании заказа'], 500);
            }
            \Log::error('Ошибка при создании заказа: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all(),
            ]);

            return response()->json([
                'message' => 'Ошибка при создании заказа',
                'error' => config('app.debug') ? $e->getMessage() : 'Внутренняя ошибка сервера',
            ], 500);
        } finally {
            if ($hadStockPrecheck) { $request->attributes->set('checkout_stock_precheck', $previousStockPrecheck); }
            else { $request->attributes->remove('checkout_stock_precheck'); }
        }
    }

    public function show(Request $request, $id): JsonResponse
    {
        // Используем Auth::user() для session-based аутентификации
        $user = \Illuminate\Support\Facades\Auth::user() ?? $request->user();

        // Маршрут защищен auth:sanctum, поэтому пользователь должен быть авторизован
        if (!$user) {
            return response()->json(['message' => 'Необходима авторизация'], 401);
        }

        // Явно загружаем заказ по ID
        $order = Order::find($id);

        if (!$order) {
            return response()->json(['message' => 'Заказ не найден'], 404);
        }

        // Проверяем что заказ принадлежит текущему пользователю
        $hasAccess = false;

        if ($order->user_id) {
            // Если у заказа есть user_id, он должен совпадать с текущим пользователем
            $hasAccess = ($order->user_id === $user->id);
        } elseif ($order->source !== 'telegram') {
            // Если заказ был создан без user_id (guest checkout), проверяем по email
            // Это позволяет пользователю видеть свои гостевые заказы после авторизации
            $orderEmail = strtolower(trim($order->contact_email ?? ''));
            $userEmail = strtolower(trim($user->email ?? ''));
            $hasAccess = ($orderEmail === $userEmail && !empty($orderEmail));
        }

        if (!$hasAccess) {
            return response()->json(['message' => 'Доступ запрещен'], 403);
        }

        $order->load([
            'items.product.taxons',
            'additionalServices',
            'address',
            'statusHistory.user',
            'shippingLocation',
            'shippingMethod.carrier',
            'deliveryHandlingType'
        ]);

        $payload = [
            'order' => new OrderResource($order),
        ];

        if ($order->canPayOnline()) {
            $gatewayClientConfig = $order->getPaymentGateway() === 'sberbank_acquiring'
                ? app(\App\Services\Payment\SberbankPaymentAttempts::class)->cachedConfig($order)
                : $this->resolveGatewayClientConfigForOrder($order);
            if ($gatewayClientConfig) {
                $payload['gateway_client_config'] = $gatewayClientConfig;
            }
        }

        return response()->json($payload);
    }

    /**
     * Конфиг для открытия платёжной формы (Сбер / Райффайзен).
     */
    public function paymentConfig(Request $request, $id): JsonResponse
    {
        $user = Auth::guard('sanctum')->user() ?? Auth::user() ?? $request->user();
        $order = Order::find($id);
        if (!$order) {
            return response()->json(['message' => 'Заказ не найден'], 404);
        }

        $hasAccess = false;
        if ($user) {
            $hasAccess = $order->user_id && $order->user_id === $user->id;
            if (!$hasAccess && $order->source !== 'telegram' && $order->contact_email) {
                $hasAccess = strtolower(trim($order->contact_email)) === strtolower(trim($user->email ?? ''));
            }
        } else {
            $hasAccess = $order->source !== 'telegram' && (int) session('last_created_order_id', 0) === (int) $order->id;
        }
          $guestToken = $request->header('X-Order-Token', '');
          if (! $hasAccess) {
              $hasAccess = app(\App\Services\Order\GuestOrderAccess::class)->valid($order, $guestToken);
          }
        if (!$hasAccess) {
            return response()->json(['message' => 'Доступ запрещен'], 403);
        }

        $payment = \Vanilo\Payment\Models\PaymentProxy::modelClass()::where('payable_type', 'order')
            ->where('payable_id', $order->id)
            ->orderByDesc('id')
            ->first();

        if (!$payment) {
            return response()->json(['message' => 'Платёж не найден'], 404);
        }

        if (! $order->canPayOnline()) {
            return response()->json(['message' => 'Этот заказ больше не ожидает онлайн-оплату.'], 422);
        }

        $gatewayClientConfig = $this->resolveGatewayClientConfigForOrder($order);

        if (!$gatewayClientConfig) {
            if ($order->getPaymentGateway() === 'sberbank_acquiring') {
                return response()->json(['message' => 'Платёж ещё не подтверждён банком. Повторите проверку позже.', 'code' => 'payment_registration_pending'], 503)
                    ->header('Cache-Control', 'no-store, private');
            }
            return response()->json(['message' => 'Онлайн-оплата для этого заказа недоступна'], 404);
        }

        $baseUrl = $this->resolveFrontendBaseUrl();
        return response()->json([
            'amount' => (float) $payment->getAmount(),
            'order_number' => $order->number,
            'success_url' => $baseUrl . '/orders/' . $order->id . '?payment=success',
            'fail_url' => $baseUrl . '/orders/' . $order->id . '?payment=fail',
            'gateway_client_config' => $gatewayClientConfig,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Конфиг шлюза для редиректа на оплату (Сбер: payformUrl, Райффайзен: publicId/url).
     */
    protected function resolveGatewayClientConfigForOrder(Order $order): ?array
    {
        $payment = $order->getLatestPayment();
        if (!$payment) {
            return null;
        }

        $method = $payment->getMethod();
        if (!$method) {
            return null;
        }

        $gateway = $method->getGateway();
        if ($gateway instanceof RaiffeisenAcquiringGateway) {
            return $gateway->getClientConfig($method);
        }
        if ($gateway instanceof RaiffeisenEcomGateway) {
            return $gateway->getClientConfig($method, $order);
        }
        if ($gateway instanceof SberbankAcquiringGateway) {
            return $gateway->getClientConfig($method, $order, true);
        }

        return null;
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        $user = \Illuminate\Support\Facades\Auth::user() ?? $request->user();

        if (!$user) {
            return response()->json(['message' => 'Необходима авторизация'], 401);
        }

        // Загружаем заказ по ID
        $order = Order::find($id);

        if (!$order) {
            return response()->json(['message' => 'Заказ не найден'], 404);
        }

        // Проверяем что заказ принадлежит текущему пользователю
        $hasAccess = false;
        if ($order->user_id) {
            $hasAccess = ($order->user_id === $user->id);
        } elseif ($order->source !== 'telegram') {
            $orderEmail = strtolower(trim($order->contact_email ?? ''));
            $userEmail = strtolower(trim($user->email ?? ''));
            $hasAccess = ($orderEmail === $userEmail && !empty($orderEmail));
        }

        if (!$hasAccess) {
            return response()->json(['message' => 'Доступ запрещен'], 403);
        }

        if (!$order->canBeCancelled()) {
            return response()->json([
                'message' => 'Заказ можно отменить только в статусе "Новый"',
            ], 422);
        }

        $request->validate(['comment' => 'nullable|string|max:1000']);
        DB::transaction(function () use ($order, $request): void {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! $locked->canBeCancelled()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['order' => 'Статус заказа изменился. Обновите страницу.']);
            }
            $locked->changeStatus(OrderStatus::CANCELLED,
                $request->input('comment') ?? 'Заказ отменен пользователем', $request->user()?->id);
        });

        return response()->json([
            'order' => new OrderResource($order->fresh(['items.product', 'address', 'statusHistory'])),
            'message' => 'Заказ отменен',
        ]);
    }

    public function repeat(Request $request, $id): JsonResponse
    {
        $user = \Illuminate\Support\Facades\Auth::user() ?? $request->user();

        if (!$user) {
            return response()->json(['message' => 'Необходима авторизация'], 401);
        }

        // Загружаем заказ по ID с товарами
        $order = Order::with('items.product')->find($id);

        if (!$order) {
            return response()->json(['message' => 'Заказ не найден'], 404);
        }

        // Проверяем что заказ принадлежит текущему пользователю
        $hasAccess = false;
        if ($order->user_id) {
            $hasAccess = ($order->user_id === $user->id);
        } elseif ($order->source !== 'telegram') {
            $orderEmail = strtolower(trim($order->contact_email ?? ''));
            $userEmail = strtolower(trim($user->email ?? ''));
            $hasAccess = ($orderEmail === $userEmail && !empty($orderEmail));
        }

        if (!$hasAccess) {
            return response()->json(['message' => 'Доступ запрещен'], 403);
        }

        if ($order->items->isEmpty()) {
            return response()->json(['message' => 'В заказе нет товаров для повторения'], 422);
        }

        $addedItems = [];
        $skippedItems = [];
        $errors = [];

        // Добавляем товары из заказа в корзину
        foreach ($order->items as $item) {
            $product = $item->product;

            if (!$product) {
                $skippedItems[] = [
                    'product_id' => $item->product_id,
                    'reason' => 'Товар не найден',
                ];
                continue;
            }
            if ($product->isSoldOnlyInBundle()) {
                $skippedItems[] = [
                    'product_id' => $item->product_id,
                    'reason' => 'Продаётся только в составе комплекта',
                ];
                continue;
            }

            // Проверяем доступность товара
            try {
                $requestedQuantity = $item->quantity;

                // Получаем текущее количество этого товара в корзине
                $existingItem = Cart::getItems()->first(function ($cartItem) use ($product) {
                    return ($cartItem->product_id ?? $cartItem->buyable->id) === $product->id;
                });
                $currentQuantityInCart = $existingItem ? $existingItem->quantity : 0;

                // Вычисляем доступное количество (максимум 100 шт. на заказ)
                $maxPerOrder = 100;
                $maxAvailable = $maxPerOrder - $currentQuantityInCart;

                // Проверяем остатки, если они есть
                $resolvedStock = $this->stockAvailabilityService->resolveAvailableStock($product);
                $availableFromStock = $resolvedStock === null
                    ? null
                    : max(0, $resolvedStock - $currentQuantityInCart);

                // Определяем доступное количество
                $availableQuantity = $maxAvailable;
                if ($availableFromStock !== null) {
                    $availableQuantity = min($availableQuantity, $availableFromStock);
                }

                // Если товар недоступен, пропускаем
                if ($availableQuantity <= 0) {
                    $skippedItems[] = [
                        'product_id' => $product->id,
                        'product_name' => $product->name,
                        'requested_quantity' => $requestedQuantity,
                        'reason' => $resolvedStock === 0
                            ? 'Товар отсутствует на складе'
                            : 'Достигнут лимит количества в корзине',
                    ];
                    continue;
                }

                // Добавляем товар в корзину
                $finalQuantity = min($availableQuantity, $requestedQuantity);

                // Если товар уже есть в корзине, удаляем его перед добавлением с новым количеством
                if ($existingItem) {
                    Cart::removeItem($existingItem);
                    $newQuantity = $currentQuantityInCart + $finalQuantity;
                    Cart::addItem($product, $newQuantity);
                } else {
                    Cart::addItem($product, $finalQuantity);
                }

                $addedItems[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => $finalQuantity,
                    'was_adjusted' => $finalQuantity < $requestedQuantity,
                ];

            } catch (\Exception $e) {
                $errors[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name ?? 'Неизвестный товар',
                    'error' => $e->getMessage(),
                ];
            }
        }

        // Формируем ответ
        $message = 'Товары добавлены в корзину';
        if (!empty($skippedItems)) {
            $skippedCount = count($skippedItems);
            $message .= ". {$skippedCount} " . ($skippedCount === 1 ? 'товар пропущен' : 'товаров пропущено') . ' (недоступны)';
        }

        return response()->json([
            'message' => $message,
            'added_items' => $addedItems,
            'skipped_items' => $skippedItems,
            'errors' => $errors,
            'added_count' => count($addedItems),
            'skipped_count' => count($skippedItems),
        ], 200);
    }
}
