<?php

namespace App\Filament\Resources\Products\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Support\Facades\Gate;

/** Проверяем право изменения карточки при открытии и повторных Livewire-запросах. */
abstract class ProductContentRelationManager extends RelationManager
{
    public function mount(): void
    {
        Gate::authorize('update', $this->getOwnerRecord());
        parent::mount();
    }

    public function hydrate(): void
    {
        Gate::authorize('update', $this->getOwnerRecord());
    }
}
