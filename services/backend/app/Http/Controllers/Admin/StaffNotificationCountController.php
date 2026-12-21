<?php

namespace App\Http\Controllers\Admin;

use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StaffNotificationCountController
{
    public function __invoke(Request $request, StaffNotificationInbox $inbox): JsonResponse
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);
        $count = $inbox->unreadCountIfAuthorized($user);
        abort_unless($count !== null, 403);

        return response()->json(['count' => $count], 200, [
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
