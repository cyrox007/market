<?php

namespace App\Http\Controllers\Admin;

use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class StaffNotificationCountController
{
    public function __invoke(Request $request, StaffNotificationAccess $access, StaffNotificationInbox $inbox): JsonResponse
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 401);
        $recipient = $access->freshRecipient($user);
        abort_unless($recipient !== null, 403);

        return response()->json(['count' => $inbox->unreadCountFor($recipient)], 200, [
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
