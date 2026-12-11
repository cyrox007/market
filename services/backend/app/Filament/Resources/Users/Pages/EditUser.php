<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Pages\EditRecord;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\ActivityAuditEvent;
use App\Models\Order\Order;
use App\Services\Audit\ActivityAudit;
use Filament\Actions;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected array $rolesToSync = [];

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            View::make('filament.resources.users.staff-summary')
                ->visible(fn (): bool => $this->record->isStaff()
                    && ($this->canSeeStaffOrders() || ActivityAudit::canView(auth()->user())))
                ->viewData(fn (): array => $this->staffSummary()),
            $this->getRelationManagersContentComponent(),
        ]);
    }

    private function canSeeStaffOrders(): bool
    {
        return OrderResource::canViewAny() && Gate::allows('view orders');
    }

    private function staffSummary(): array
    {
        $canSeeAudit = ActivityAudit::canView(auth()->user());
        $canSeeOrders = $this->canSeeStaffOrders();
        $activity = ActivityAuditEvent::query()->where('actor_id', $this->record->getKey());
        if (! $canSeeOrders) {
            $activity->where(fn ($query) => $query->whereNull('subject_type')->orWhere('subject_type', '!=', 'order'));
        }

        $orders = Order::query()->where(function ($query) use ($activity, $canSeeAudit): void {
            $query->where('user_id', $this->record->getKey());
            if ($canSeeAudit) {
                $query->orWhereIn('id', (clone $activity)->where('subject_type', 'order')
                    ->where('event_type', 'order.created')->where('result', 'success')->select('subject_id'));
            }
        });

        return [
            'canSeeAudit' => $canSeeAudit,
            'canSeeOrders' => $canSeeOrders,
            'staffId' => $this->record->getKey(),
            'events' => $canSeeAudit ? (clone $activity)->with(['product:id,name', 'order:id,number'])
                ->latest()->orderByDesc('id')->limit(10)->get() : collect(),
            'orders' => $canSeeOrders ? $orders->latest()->orderByDesc('id')->limit(10)->get() : collect(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('activity_audit')->label('История действий')
                ->visible(fn () => \App\Services\Audit\ActivityAudit::canView(auth()->user()))
                ->url(fn () => \App\Filament\Resources\ActivityAudit\ActivityAuditResource::getUrl('user-timeline', ['userId' => $this->record->id])),
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // Загружаем роли пользователя для отображения в форме
        $this->record->load('roles');
        $data['roles'] = $this->record->roles->pluck('id')->toArray();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Сохраняем роли для последующей синхронизации
        $this->rolesToSync = $data['roles'] ?? [];
        if (config('activity_audit.enabled') && ! auth()->user()?->hasRole('super_admin') && $this->rolesToSync !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['data.roles' => 'Назначать роли сотрудников может только суперадминистратор.']);
        }
        // Удаляем роли из данных, чтобы не пытаться сохранить их напрямую
        unset($data['roles']);

        return $data;
    }

    protected function afterSave(): void
    {
        $before = $this->record->roles()->pluck('roles.id')->sort()->values()->all();
        // Синхронизируем роли после сохранения пользователя
        if (isset($this->rolesToSync) && ! empty($this->rolesToSync)) {
            // Получаем роли по ID
            $roles = \Spatie\Permission\Models\Role::whereIn('id', $this->rolesToSync)->pluck('name')->toArray();
            $this->record->syncRoles($roles);
            // Очищаем кеш разрешений
            app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        } elseif (isset($this->rolesToSync) && empty($this->rolesToSync)) {
            // Если роли не выбраны, удаляем все роли
            $this->record->syncRoles([]);
            app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        }
        $after = $this->record->roles()->pluck('roles.id')->sort()->values()->all();
        if ($before !== $after) {
            app(\App\Services\Audit\ActivityAudit::class)->record('security', 'user.roles_changed', 'user', (int) $this->record->id, details: ['fields' => ['roles'], 'changed_count' => count(array_diff($before, $after)) + count(array_diff($after, $before))]);
        }
    }

    public function getTitle(): string
    {
        return __('filament/admin_sv/edit_user.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('filament/admin_sv/edit_user.title');
    }
}
