<?php

namespace App\Policies;

use App\Models\Shipping\DeliveryZone;
use App\Models\User;

class DeliveryZonePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin']);
    }

    public function view(User $user, DeliveryZone $zone): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DeliveryZone $zone): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, DeliveryZone $zone): bool
    {
        return $this->viewAny($user) && ! $zone->deliveryProfiles()->exists();
    }
}
