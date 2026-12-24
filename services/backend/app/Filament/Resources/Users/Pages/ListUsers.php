<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    public function getTabs(): array
    {
        $staffRoles = static fn ($roles) => $roles->whereIn('roles.name', User::STAFF_ROLES);

        return [
            'customers' => Tab::make('Покупатели')
                ->modifyQueryUsing(fn ($query) => $query->whereDoesntHave('roles', $staffRoles)),
            'staff' => Tab::make('Сотрудники')
                ->modifyQueryUsing(fn ($query) => $query->whereHas('roles', $staffRoles)),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
    public function getTitle(): string
    {
        return __('filament/admin_sv/list_users.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('filament/admin_sv/list_users.title');
    }

}
