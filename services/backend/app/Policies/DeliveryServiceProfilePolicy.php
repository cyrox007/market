<?php

namespace App\Policies;

use App\Models\Shipping\DeliveryServiceProfile;
use App\Models\User;

class DeliveryServiceProfilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole(['admin', 'super_admin']);
    }

    public function view(User $user, DeliveryServiceProfile $profile): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DeliveryServiceProfile $profile): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, DeliveryServiceProfile $profile): bool
    {
        return $this->viewAny($user) && ! $profile->deliveryProfiles()->exists();
    }
}
