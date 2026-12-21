<?php

namespace App\Policies;

use App\Models\Product\Product;
use App\Models\User;

class ProductPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('viewAny products');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Product $product): bool
    {
        return $user->can('view products');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('create products');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Product $product): bool
    {
        return $user->can('update products');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function updateCommercial(User $user, Product $product): bool
    {
        return $user->can('update product_commercial');
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->can('delete products');
    }
}
