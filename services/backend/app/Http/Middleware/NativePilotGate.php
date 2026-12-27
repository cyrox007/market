<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class NativePilotGate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('native_pilot.enabled') !== true) {
            return response()->json(['message' => 'Not Found'], 404)->header('Cache-Control', 'private, no-store');
        }
        // Cleartext is allowed only on an explicit local/testing loopback fixture.
        $fixture = app()->environment(['local', 'testing'])
            && in_array($request->ip(), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '::1'], true);
        if (! $request->isSecure() && ! $fixture) {
            return response()->json(['message' => 'HTTPS required'], 403)->header('Cache-Control', 'private, no-store');
        }
        // Only the explicit bearer route contract; this must not consume browser cookies.
        if ($request->headers->has('Cookie')) {
            return response()->json(['message' => 'Unauthenticated'], 401)->header('Cache-Control', 'private, no-store');
        }
        // API errors must remain JSON even for a request without Accept.
        $request->headers->set('Accept', 'application/json');
        $response = $next($request);
        return $response->header('Cache-Control', 'private, no-store')->header('Vary', 'Authorization');
    }
}
