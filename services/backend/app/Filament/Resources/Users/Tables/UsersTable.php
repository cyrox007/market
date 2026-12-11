<?php

namespace App\Filament\Resources\Users\Tables;

use App\Support\AdminAccessCatalog;
use App\Models\User;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('filament/admin_sv/user_resource.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('filament/admin_sv/user_resource.email'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone')
                    ->label(__('filament/admin_sv/user_resource.phone'))
                    ->sortable()
                    ->searchable(),
                TextColumn::make('roles.name')
                    ->label('Роли')
                    ->formatStateUsing(fn ($state): string => is_array($state)
                        ? implode(', ', array_map(fn ($name): string => AdminAccessCatalog::roleTitle((string) $name), $state))
                        : AdminAccessCatalog::roleTitle((string) $state))
                    ->badge()
                    ->separator(',')
                    ->visible(fn ($livewire) => $livewire->activeTab === 'staff')
                    ->color('primary'),
                TextColumn::make('orders_count')
                    ->label(__('filament/admin_sv/user_resource.orders_count'))
                    ->counts('orders')
                    ->visible(fn ($livewire) => $livewire->activeTab !== 'staff')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('filament/admin_sv/user_resource.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('email_verified_at')
                    ->label('Подтверждение почты')
                    ->placeholder('Любое')
                    ->trueLabel('Подтверждена')
                    ->falseLabel('Не подтверждена')
                    ->nullable(),
                SelectFilter::make('staff_role')
                    ->label('Роль сотрудника')
                    ->options(array_combine(User::STAFF_ROLES, array_map(AdminAccessCatalog::roleTitle(...), User::STAFF_ROLES)))
                    ->visible(fn ($livewire) => $livewire->activeTab === 'staff')
                    ->query(fn ($query, array $data, $livewire) => $livewire->activeTab === 'staff' && filled($data['value'] ?? null)
                        ? $query->whereHas('roles', fn ($roles) => $roles->where('roles.name', $data['value']))
                        : $query),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
