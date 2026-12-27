<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderListResource;
use App\Models\Order\Order;
use App\Models\Settings\PublicAuthSettings;
use App\Models\User;
use App\Services\NativePilot\CustomerSession;
use App\Services\Order\CustomerOrderPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NativePilotController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        if (! PublicAuthSettings::current()->login_enabled) {
            return response()->json(['message' => 'Вход на сайт временно отключён.', 'code' => 'public_login_disabled'], 403);
        }
        $input = $request->validate(['email' => 'required|email|max:254', 'password' => 'required|string|max:1024']);
        return DB::transaction(function () use ($input): JsonResponse {
            $user = \App\Services\Account\PasswordCredential::match($input['email'], $input['password'], lock: true);
            if (! $user || ! CustomerSession::eligible($user)) {
                throw ValidationException::withMessages(['email' => ['Неверный email или пароль либо вход недоступен.']]);
            }
            $tokens = $user->tokens()->where('name', 'like', CustomerSession::PREFIX.'%');
            (clone $tokens)->where('expires_at', '<=', now())->delete();
            if ($tokens->count() >= CustomerSession::MAX_SESSIONS) {
                return response()->json(['message' => 'Повторите вход позднее.'], 429);
            }
            $expires = now()->addMinutes(CustomerSession::MINUTES);
            $issued = $user->createToken(CustomerSession::name($user), [CustomerSession::ABILITY], $expires);
            return response()->json(['token' => $issued->plainTextToken, 'expires_at' => $expires->toISOString(), 'user' => $this->profile($user)]);
        });
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->profile($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'OK']);
    }

    public function orders(Request $request, OrderController $orders)
    {
        // Use the existing compact paginator, never the unbounded legacy list.
        $request->merge(['view' => 'compact']);
        return $orders->index($request);
    }

    public function order(Request $request, string $id): JsonResponse
    {
        // Customer-only ownership. Reuse compact item preview and presentation;
        // no guest-email fallback, gateway lookup, payment URLs or contact details.
        $order = Order::query()->where('user_id', $request->user()->id)->whereKey($id)
            ->withCount('items')->with(['items.product.media', 'items.product.parentProduct.media'])->firstOrFail();
        app(CustomerOrderPresentation::class)->preload([$order]);
        return response()->json(['order' => (new OrderListResource($order))->resolve($request)]);
    }

    public function settings(Request $request): JsonResponse
    {
        // Service mail preference is independent of future native push and marketing.
        return response()->json(['settings' => ['email_order_notifications' => $request->user()->email_order_notifications ?? true]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $input = $request->validate(['email_order_notifications' => 'required|boolean']);
        if (array_diff(array_keys($request->all()), ['email_order_notifications'])) {
            throw ValidationException::withMessages(['settings' => ['Недопустимый параметр.']]);
        }
        $request->user()->fill($input)->save();
        return $this->settings($request);
    }

    private function profile(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }
}
