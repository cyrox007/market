<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Private browser API; never expose or accept room photos over plaintext production transport. */
final class InteriorPreparationPrivacy
{
    public function handle(Request $request, Closure $next): Response
    {
        $fixture = app()->environment(['local', 'testing']) && in_array($request->ip(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '::1'], true);
        if (! $request->isSecure() && ! $fixture) {
            return response()->json(['message' => 'Требуется HTTPS.'], 403)->header('Cache-Control', 'private, no-store');
        }
        $response = $next($request);

        return $response->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, Authorization')->header('X-Content-Type-Options', 'nosniff');
    }
}
