<?php

namespace App\Policies;

use App\Models\Product\OzonSelectedReview;
use App\Models\User;

final class OzonSelectedReviewPolicy
{
    public function viewAny(User $user): bool
    {
        return app(ReviewPolicy::class)->viewAny($user) && $user->can('view reviews');
    }

    public function view(User $user, OzonSelectedReview $review): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, OzonSelectedReview $review): bool
    {
        return $this->viewAny($user) && $user->can('update reviews');
    }
}
