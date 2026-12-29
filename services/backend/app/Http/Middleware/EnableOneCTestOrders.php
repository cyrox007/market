<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnableOneCTestOrders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('onec_test_orders.enabled', false)) {
            return response()->json(['message' => 'Test integration disabled'], 404)->header('Cache-Control', 'private, no-store');
        }
        if (! app()->environment('testing') && ! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS required'], 403)->header('Cache-Control', 'private, no-store');
        }

        $response = $next($request);
        $response->headers->set('X-1C-Test-Mode', '1');

        return $response;
    }
}
