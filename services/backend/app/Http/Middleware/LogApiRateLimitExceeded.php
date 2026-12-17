<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogApiRateLimitExceeded
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() !== 429 || ! $request->is('api/*')) {
            return $response;
        }

        $route = $request->route();
        $routeUri = is_object($route) && method_exists($route, 'uri')
            ? (string) $route->uri()
            : $request->path();
        $routeName = is_object($route) && method_exists($route, 'getName')
            ? $route->getName()
            : null;

        $userId = $request->user()?->getAuthIdentifier();
        $clientType = $userId === null ? 'ip' : 'user';
        $identifier = $userId === null ? (string) ($request->ip() ?? 'unknown') : (string) $userId;
        $clientHash = hash_hmac(
            'sha256',
            $clientType.':'.$identifier,
            (string) config('app.key'),
        );

        $context = [
            'route' => $routeName ?: $routeUri,
            'route_uri' => $routeUri,
            'method' => $request->method(),
            'limiter' => $this->limiterName($route),
            'client_type' => $clientType,
            'client_hash' => $clientHash,
            'retry_after' => $response->headers->get('Retry-After'),
        ];

        try {
            Log::channel('rate_limits')->warning('api.rate_limit.exceeded', $context);
        } catch (Throwable $error) {
            // A logging backend failure must never replace the original 429 response.
            report($error);
        }

        return $response;
    }

    private function limiterName(mixed $route): ?string
    {
        if (! is_object($route) || ! method_exists($route, 'gatherMiddleware')) {
            return null;
        }

        foreach ($route->gatherMiddleware() as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            foreach (['throttle:', 'ThrottleRequests:'] as $prefix) {
                $position = strpos($entry, $prefix);
                if ($position !== false) {
                    return trim(substr($entry, $position + strlen($prefix)));
                }
            }
        }

        return null;
    }
}
