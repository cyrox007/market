<?php

namespace App\Policies;

use App\Models\Order\Order;
use App\Models\User;

class OrderPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('viewAny orders');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Order $order): bool
    {
        return $this->canViewOrders($user);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('create orders');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Order $order): bool
    {
        return $this->canUpdateOrders($user);
    }

    /** Доступность типа служебного события без создания/выбора заказа.
     * Фактическая доставка всегда проверяет view/update конкретной записи.
     */
    public function receiveStaffNotifications(User $user): bool
    {
        return $this->canViewOrders($user) && $this->canUpdateOrders($user);
    }

    private function canViewOrders(User $user): bool
    {
        return $user->can('view orders');
    }

    private function canUpdateOrders(User $user): bool
    {
        return $user->can('update orders');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Order $order): bool
    {
        return $user->can('delete orders');
    }
}
