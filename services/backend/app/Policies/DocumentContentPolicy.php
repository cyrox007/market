<?php

namespace App\Policies;

use App\Models\Page\DocumentCategory;
use App\Models\Page\DocumentsPage;
use App\Models\Page\SiteDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Управление юридически значимым контентом доступно администраторам. */
class DocumentContentPolicy
{
    private function allowed(User $user): bool
    {
        return $user->hasAnyRole(['super_admin', 'admin']);
    }

    public function viewAny(User $user): bool
    {
        return $this->allowed($user);
    }

    public function view(User $user, Model $record): bool
    {
        return $this->allowed($user);
    }

    public function create(User $user): bool
    {
        return $this->allowed($user);
    }

    public function update(User $user, Model $record): bool
    {
        return $this->allowed($user);
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->allowed($user) && ! ($record instanceof DocumentsPage)
            && ! ($record instanceof DocumentCategory && $record->documents()->exists())
            && ! ($record instanceof SiteDocument && $record->sealed);
    }
}
