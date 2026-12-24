<?php

namespace App\Policies;

use App\Models\SupportConversation;
use App\Models\User;

final class SupportConversationPolicy
{
    public function viewAny(User $user): bool { return $user->isStaff() && $user->can('viewAny support_conversations'); }
    public function view(User $user, SupportConversation $conversation): bool { return $this->viewAny($user) && $user->can('view support_conversations') && (! $conversation->isRestricted() || $user->can('moderate support_conversations')); }
    public function update(User $user, SupportConversation $conversation): bool { return $this->view($user, $conversation) && ! $conversation->isRestricted() && $user->can('update support_conversations'); }
    public function moderate(User $user, SupportConversation $conversation): bool { return $this->view($user, $conversation) && $user->can('moderate support_conversations'); }
    public function create(User $user): bool { return false; }
    public function delete(User $user, SupportConversation $conversation): bool { return false; }
}
