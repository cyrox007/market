<?php

namespace App\Http\Controllers\Admin;

use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\WebPush\StaffPushActivation;
use App\Services\StaffNotifications\WebPush\StaffPushDevices;
use App\Services\StaffNotifications\WebPush\StaffPushDeliveryChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StaffPushController
{
    private function recipient(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $request->hasSession(), 401);
        $recipient = app(StaffNotificationAccess::class)->freshRecipient($user);
        abort_unless($recipient && app(StaffPushDevices::class)->maySubscribe($recipient), 403);
        return $recipient;
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie');
    }

    public function worker()
    {
        $script = StaffPushActivation::current()
            ? file_get_contents(resource_path('js/staff-push-worker.js'))
            : "self.addEventListener('activate', event => event.waitUntil((async () => { const s = await self.registration.pushManager.getSubscription(); if (s) await s.unsubscribe(); await self.registration.unregister(); })()));";
        return response($script)->header('Content-Type', 'application/javascript')->header('Cache-Control', 'no-store')
            ->header('Service-Worker-Allowed', '/office/');
    }

    public function status(Request $request, StaffPushDevices $devices): JsonResponse
    {
        $user = $this->recipient($request);
        $active = StaffPushActivation::current() !== null;
        return $this->json(['enabled' => $active, 'subscribed' => $active && (bool) $devices->active($user->id, $request->cookie(StaffPushDevices::COOKIE)),
            'owner_id' => $user->id, 'scope' => StaffPushDevices::scope($user->id,$request->session()->getId(),(int)$user->staff_push_consent_revision),
            'device_count' => $devices->countActive($user->id), 'public_key' => $active ? StaffPushActivation::vapid()['publicKey'] : null]);
    }

    public function subscribe(Request $request, StaffPushDevices $devices): JsonResponse
    {
        $user = $this->recipient($request);
        $input = $request->validate(['owner_id'=>'required|integer','scope'=>'required|string|size:64','endpoint'=>'required|string|max:2048',
            'keys'=>'required|array:p256dh,auth','keys.p256dh'=>'required|string|max:128','keys.auth'=>'required|string|max:64','expirationTime'=>'nullable|integer|min:0|max:4102444800000']);
        abort_unless((int)$input['owner_id'] === (int)$user->id,409);
        $token = $devices->subscribe($user->id,$request->cookie(StaffPushDevices::COOKIE),$input,$request->session()->getId(),$input['scope']);
        return $this->json(['subscribed'=>true])->cookie(StaffPushDevices::COOKIE,$token,60*24*StaffPushDevices::CONSENT_DAYS,'/',null,true,true,false,'strict');
    }

    public function revoke(Request $request, StaffPushDevices $devices): JsonResponse
    {
        $user = $this->recipient($request);
        $input = $request->validate(['owner_id'=>'required|integer','scope'=>'required|string|size:64','all'=>'required|boolean']);
        abort_unless((int)$input['owner_id'] === (int)$user->id,409);
        $scope = $devices->revokeExplicitly($user->id,$request->cookie(StaffPushDevices::COOKIE),$request->session()->getId(),$input['scope'],(bool)$input['all']);
        return $this->json(['subscribed'=>false,'scope'=>$scope]);
    }

    public function resolve(Request $request, StaffPushDeliveryChannel $channel): JsonResponse
    {
        $user = $this->recipient($request);
        $input = $request->validate(['action'=>'required|string|max:2048']);
        $path = $channel->resolve($user,$request->cookie(StaffPushDevices::COOKIE),$input['action']);
        abort_unless($path,404);
        return $this->json(['web_path'=>$path]);
    }
}
