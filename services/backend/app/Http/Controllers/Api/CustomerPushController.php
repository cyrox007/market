<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CustomerNotifications\WebPush\PushChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class CustomerPushController extends Controller
{
    private function owner(Request $request): int
    {
        // Browser device consent is bound to the storefront session, never a personal API token.
        $id = Auth::guard('web')->id();
        abort_unless($request->hasSession() && $id && (int) $id === (int) $request->user()->id, 403);
        return (int) $id;
    }

    private function scope(Request $request, int $owner): string
    {
        return PushChannel::sessionScope($owner, $request->session()->getId(), (int) $request->user()->push_consent_revision);
    }

    private function response(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, Authorization');
    }

    public function status(Request $request, PushChannel $push): JsonResponse
    {
        $owner = $this->owner($request);
        $enabled = $push->enabled();
        return $this->response(['enabled' => $enabled, 'subscribed' => $enabled && (bool) $push->active($owner, $request->cookie(PushChannel::COOKIE)),
            'account_enabled' => (bool) $request->user()->push_notifications, 'scope' => $this->scope($request, $owner),
            'public_key' => $enabled ? PushChannel::vapid()['publicKey'] : null]);
    }

    public function subscribe(Request $request, PushChannel $push): JsonResponse
    {
        $owner = $this->owner($request);
        $input = $request->validate(['owner_id' => 'required|integer', 'scope' => 'required|string|size:64', 'endpoint' => 'required|string|max:2048', 'keys' => 'required|array:p256dh,auth',
            'keys.p256dh' => 'required|string|max:128', 'keys.auth' => 'required|string|max:64',
            'expirationTime' => 'nullable|integer|min:0|max:4102444800000']);
        abort_unless((int) $input['owner_id'] === $owner, 409);
        $token = $push->subscribe($owner, $request->cookie(PushChannel::COOKIE), $input, $request->session()->getId(), $input['scope']);
        return $this->response(['subscribed' => true])->cookie(PushChannel::COOKIE, $token, 60 * 24 * PushChannel::CONSENT_DAYS, '/', null, true, true, false, 'strict');
    }

    public function revoke(Request $request, PushChannel $push): JsonResponse
    {
        $owner = $this->owner($request);
        $input = $request->validate(['owner_id' => 'required|integer', 'scope' => 'required|string|size:64']);
        abort_unless((int) $input['owner_id'] === $owner, 409);
        $scope = $push->revokeExplicitly($owner, $request->cookie(PushChannel::COOKIE), $request->session()->getId(), $input['scope']);
        return $this->response(['subscribed' => false, 'scope' => $scope]);
    }

    public function resolve(Request $request, PushChannel $push): JsonResponse
    {
        $owner = $this->owner($request);
        $input = $request->validate(['action' => 'required|string|max:2048']);
        $path = $push->resolve($owner, $request->cookie(PushChannel::COOKIE), $input['action']);
        abort_unless($path, 404);
        return $this->response(['web_path' => $path]);
    }
}
