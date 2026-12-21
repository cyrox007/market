<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use Illuminate\Support\Collection;

interface BatchAuthorizesStaffNotifications extends EventType
{
    /**
     * Те же актуальные правила, что в allows(), но с общей загрузкой объектов.
     *
     * @param  Collection<int, StaffNotificationEvent>  $events
     * @return list<int> ID разрешённых событий из входного набора.
     */
    public function allowedEventIds(User $user, Collection $events): array;
}
