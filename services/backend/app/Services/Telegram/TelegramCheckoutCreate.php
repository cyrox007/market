<?php
namespace App\Services\Telegram;

use App\Http\Controllers\Api\OrderController;
use App\Http\Middleware\CheckoutIdempotency;
use App\Models\TelegramDialogue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;

/** In-process use of the shared checkout pipeline. No HTTP session impersonation or second order creator. */
final class TelegramCheckoutCreate
{
    public function __construct(private TelegramCart $cart, private TelegramLegalTerms $terms) {}

    public function create(TelegramDialogue $dialogue, array $context): array
    {
        $quote = $context['quote'] ?? null;
        $terms = $this->terms->current();
        if (! $terms || $terms !== ($context['terms'] ?? null) || ! is_array($quote)
            || ! is_string($context['key'] ?? null) || ! is_string($context['consented_at'] ?? null)) {
            throw ValidationException::withMessages(['checkout' => 'Подтверждение устарело.']);
        }
        $consents = [...$terms, 'personal_data_accepted_at' => $context['consented_at'], 'accepted_at' => now()->toISOString(), 'offer' => true, 'personal_data' => true];
        $data = [...$quote['selection'], ...$context['contact'], 'payment_method' => 'cash', 'accept_offer' => true, 'accept_personal_data' => true,
            'expected_subtotal' => $quote['subtotal'], 'expected_pricing_signature' => $quote['pricing_signature'],
            'expected_fulfillment_cost' => $quote['fulfillment_cost'], 'expected_fulfillment_signature' => $quote['fulfillment_signature']];
        $internal = Request::create('/internal/telegram/checkout', 'POST', $data, [], [], ['HTTP_IDEMPOTENCY_KEY' => $context['key'], 'HTTP_ACCEPT' => 'application/json']);
        $internal->setUserResolver(static fn () => null);
        $original = request();
        app()->instance('request', $internal); Facade::clearResolvedInstance('request');
        try {
            $response = $this->cart->forCheckout($dialogue, fn ($cart) => app(CheckoutIdempotency::class)->handleTelegram($internal,
                fn ($request) => app(OrderController::class)->storeForTelegram($request, $dialogue, $cart, $consents, $quote['fulfillment_signature'])));
            $body = json_decode($response->getContent(), true);
            if ($response->getStatusCode() === 201 && is_string($body['order']['number'] ?? null)) {
                return ['status' => 'created', 'number' => $body['order']['number']];
            }
            return ['status' => $response->getStatusCode() === 409 ? 'changed' : 'unavailable'];
        } finally {
            app()->instance('request', $original); Facade::clearResolvedInstance('request');
        }
    }
}
