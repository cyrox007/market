<?php

namespace App\Http\Middleware;

use App\Services\Integration\OneCOrdersAccessTokens;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dedicated machine credentials for the read-only 1C order and product exports.
 * No administrator cookie, customer Sanctum token or outgoing 1C key.
 */
class AuthorizeOneCOrdersRead
{
    public function handle(Request $request, Closure $next, string $ability = OneCOrdersAccessTokens::READ_ABILITY): Response
    {
        // The proxy must correctly forward HTTPS; do not accept tokens over
        // plaintext transport in production even when the token is invalid.
        if (app()->isProduction() && ! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS required'], 403)
                ->header('Cache-Control', 'private, no-store');
        }

        $supplied = $request->header('X-1C-Orders-Token');
        if (! is_string($supplied) || strlen($supplied) < 32 || strlen($supplied) > 256) {
            return response()->json(['message' => 'Unauthorized'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        // Existing environment-managed token continues to work when explicitly
        // enabled; new admin-issued credentials are independent of that switch.
        $expected = (string) config('onec_orders_read.token', '');
        // Preserve the existing live-route compatibility, but the reserved
        // read secret alone must never acknowledge synthetic orders.
        $legacy = $ability !== OneCOrdersAccessTokens::TEST_WRITE_ABILITY
            && (bool) config('onec_orders_read.enabled', false)
            && strlen($expected) >= 32
            && hash_equals(hash('sha256', $expected), hash('sha256', $supplied));

        // The isolated, feature-flagged test routes accept the corresponding
        // live permission as well. Dedicated test credentials remain test-only:
        // never map a live route back to a test permission.
        $fallbackAbility = match ($ability) {
            OneCOrdersAccessTokens::TEST_READ_ABILITY => OneCOrdersAccessTokens::READ_ABILITY,
            OneCOrdersAccessTokens::TEST_WRITE_ABILITY => OneCOrdersAccessTokens::WRITE_STATUS_ABILITY,
            default => null,
        };
        $tokens = app(OneCOrdersAccessTokens::class);
        $record = $legacy ? null : $tokens->authenticate($supplied, $request->ip(), $ability);
        if (! $legacy && $record === null && $fallbackAbility !== null) {
            $record = $tokens->authenticate($supplied, $request->ip(), $fallbackAbility);
        }
        if (! $legacy && $record === null) {
            return response()->json(['message' => 'Unauthorized'], 401)
                ->header('Cache-Control', 'private, no-store');
        }

        if ($record !== null) {
            $request->attributes->set('onec_orders_access_token_id', $record->id);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }
}
