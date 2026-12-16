<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vanilo\Cart\Facades\Cart;

/**
 * Единый эндпоинт счётчиков шапки: корзина, избранное, сравнение — одним запросом,
 * чтобы шапка не делала три отдельных обращения. Данные по сессии (api-session).
 */
class CountersController extends Controller
{
    /** Private initial storefront state; SSR only needs the summary. */
    public function bootstrap(Request $request): JsonResponse
    {
        $summary = [
            'user' => app(AuthController::class)->me($request)->getData(true)['user'],
            'counters' => $this->index($request)->getData(true),
        ];

        if (! $request->boolean('summary')) {
            // Resolve lists before cart mutates the delivery context of the request.
            $wishlist = app(WishlistController::class)->index($request);
            $summary['wishlist'] = $wishlist instanceof JsonResponse
                ? $wishlist->getData(true)
                : $wishlist->response($request)->getData(true);
            $summary['compare'] = app(CompareController::class)->index($request)->getData(true);
            $summary['cart'] = app(CartController::class)->index($request)->getData(true);
            $summary['counters']['cart'] = $summary['cart']['item_count'];
        }

        $response = response()->json($summary)->header('Cache-Control', 'private, no-store');
        $response->setVary(['Cookie', 'Authorization']);

        return $response;
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'cart' => Cart::itemCount(),
            'wishlist' => count($request->session()->get('wishlist', [])),
            'compare' => count($request->session()->get('compare', [])),
        ]);
    }
}
