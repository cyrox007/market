<?php

namespace App\Services\StaffNotifications;

use App\Models\StaffNotificationEvent;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Gate;

final class StaffNotificationLinks
{
    public function __construct(private StaffNotificationAccess $access) {}

    /** Ссылка из центра; дополнительно сохраняем штатную проверку ресурса под сессией. */
    public function relativeFor(StaffNotificationEvent $event, User $user): ?string
    {
        return $this->resolve($event, $user, true);
    }

    /** Абсолютная ссылка для фонового канала, без обращения к текущей сессии. */
    public function absoluteFor(StaffNotificationEvent $event, User $user): ?string
    {
        $path = $this->resolve($event, $user, false);
        $base = parse_url((string) config('app.url'));
        if ($path === null || ! is_array($base)
            || ! in_array($base['scheme'] ?? null, ['http', 'https'], true)
            || empty($base['host']) || isset($base['user']) || isset($base['pass'])
            || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        $host = $base['host'].(isset($base['port']) ? ':'.$base['port'] : '');

        return $base['scheme'].'://'.$host.$path;
    }

    private function resolve(StaffNotificationEvent $event, User $user, bool $session): ?string
    {
        $recipient = $this->access->freshRecipient($user);
        $panel = Filament::getPanel('admin_sv', true);
        if (! $recipient || ! $panel
            || ($session && (string) auth($panel->getAuthGuard())->id() !== (string) $recipient->getKey())) {
            return null;
        }
        $target = $this->access->linkedTarget($event, $recipient);
        if (! $target || ! is_subclass_of($target->resource, Resource::class)
            || ! in_array($target->resource, $panel->getResources(), true)
            || ! in_array($target->page, ['view', 'edit'], true)) {
            return null;
        }
        $resource = $target->resource;
        if (! $resource::hasPage($target->page)) {
            return null;
        }

        // Внешний канал не имеет права автоматически обходить область выборки ресурса.
        // Тип события обязан явно предоставить запрос для конкретного получателя.
        if (! $session && $target->recipientQuery === null) {
            return null;
        }
        $query = $target->recipientQuery !== null
            ? ($target->recipientQuery)($recipient)
            : $resource::getEloquentQuery();
        if (! $query instanceof \Illuminate\Database\Eloquent\Builder
            || $query->getModel()::class !== $resource::getModel()) {
            return null;
        }
        $record = $query->whereKey($target->recordKey)->first();
        // В HTTP дополнительно сохраняем штатную выборку страницы Filament
        // даже при ошибке нового поставщика цели.
        if ($record && $session && $target->recipientQuery !== null
            && ! $resource::getEloquentQuery()->whereKey($record->getKey())->exists()) {
            return null;
        }
        if (! $record) {
            return null;
        }
        $authorized = $session
            ? ($target->page === 'view' ? $resource::canView($record) : $resource::canEdit($record))
            : Gate::forUser($recipient)->allows($target->page === 'view' ? 'view' : 'update', $record);
        if (! $authorized) {
            return null;
        }

        return $resource::getUrl($target->page, ['record' => $record] + $target->parameters,
            isAbsolute: false, panel: 'admin_sv');
    }
}
