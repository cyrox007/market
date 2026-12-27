<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\NativePilot\CustomerSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class NativePilotSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('sanctum');
        $authenticated = $guard->user();
        $token = $authenticated?->currentAccessToken();
        if (! $authenticated instanceof User || ! $token instanceof PersonalAccessToken || ! $request->bearerToken()) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }
        // Re-read the owner and token after the guard check. Serialize requests against
        // account/credential change and explicit logout, always lock owner first.
        return DB::transaction(function () use ($request, $next, $authenticated, $token, $guard): Response {
            $user = User::query()->lockForUpdate()->find($authenticated->id);
            $current = $user?->tokens()->whereKey($token->getKey())->lockForUpdate()->first();
            if (! $user || ! $current || ! CustomerSession::valid($current, $user)) {
                return response()->json(['message' => 'Unauthenticated'], 401);
            }
            $guard->setUser($user->withAccessToken($current));
            $previous = Auth::getDefaultDriver();
            $resolver = $request->getUserResolver();
            Auth::shouldUse('sanctum');
            $request->setUserResolver(fn () => $user);
            try { return $next($request); }
            finally { Auth::shouldUse($previous); $request->setUserResolver($resolver); }
        });
    }
}
