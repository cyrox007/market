<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\StaffNotifications\EventType;
use App\Services\StaffNotifications\Registry;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationSubscriptions;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use InvalidArgumentException;

final class StaffNotificationPreferences extends Page
{
    protected static ?string $title = 'Настройки уведомлений';

    protected static ?string $slug = 'staff-notification-preferences';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.staff-notification-preferences';

    public static function canAccess(): bool
    {
        $user = auth('web')->user();
        $panel = Filament::getPanel('admin_sv', true);

        return $user instanceof User && $panel !== null && $user->canAccessPanel($panel);
    }

    public function mount(): void
    {
        $this->recipient();
    }

    public function hydrate(): void
    {
        $this->recipient();
    }

    public function setEvent(mixed $event, mixed $enabled): void
    {
        $recipient = $this->recipient();
        abort_unless(func_num_args() === 2 && is_string($event) && is_bool($enabled), 422);
        $type = $this->allowedType($event, $recipient);

        app(StaffNotificationSubscriptions::class)->setEnabled(
            $recipient, $event, $enabled, $type->definition()['subscribed'] ?? true,
        );

        $this->noticeSaved();
    }

    public function setChannel(mixed $event, mixed $channel, mixed $enabled): void
    {
        $recipient = $this->recipient();
        abort_unless(func_num_args() === 3 && is_string($event) && is_string($channel) && is_bool($enabled), 422);
        $type = $this->allowedType($event, $recipient);
        $channels = app(Registry::class)->preferenceChannels($type);
        abort_unless(array_key_exists($channel, $channels), 404);

        // Независимое изменение одного предпочтения, даже если другая вкладка
        // недавно отключила событие. Общая подписка всегда сохраняет приоритет.
        app(StaffNotificationSubscriptions::class)->setChannelEnabled(
            $recipient, $event, $channel, $enabled, $channels[$channel]['default'],
        );

        $this->noticeSaved();
    }

    protected function getViewData(): array
    {
        $recipient = $this->recipient();
        $registry = app(Registry::class);
        $access = app(StaffNotificationAccess::class);
        $preferences = app(StaffNotificationSubscriptions::class)->preferencesForUser($recipient);
        $categories = [];

        foreach ($registry->events() as $code => $type) {
            if (! $access->allowsPreferences($type, $recipient)) {
                continue;
            }

            $definition = $type->definition();
            $stored = $preferences[$code] ?? [];
            $channels = [];
            foreach ($registry->preferenceChannels($type) as $channel => $metadata) {
                $channels[$channel] = array_replace($metadata, [
                    'enabled' => $stored[$channel] ?? $metadata['default'],
                ]);
            }

            $categories[$definition['category']][$code] = [
                'title' => $definition['title'],
                'description' => $definition['description'] ?? '',
                'enabled' => $stored[StaffNotificationSubscriptions::ALL_CHANNELS] ?? ($definition['subscribed'] ?? true),
                'channels' => $channels,
            ];
        }

        return ['categories' => $categories, 'staffPushAvailable' => app(\App\Services\StaffNotifications\WebPush\StaffPushDevices::class)->maySubscribe($recipient) && (\App\Services\StaffNotifications\WebPush\StaffPushActivation::current() !== null || request()->cookie(\App\Services\StaffNotifications\WebPush\StaffPushDevices::COOKIE))];
    }

    private function recipient(): User
    {
        $user = auth('web')->user();
        abort_unless($user instanceof User, 401);
        $recipient = app(StaffNotificationAccess::class)->freshRecipient($user);
        abort_unless($recipient !== null, 403);

        return $recipient->loadMissing(['roles.permissions', 'permissions']);
    }

    private function allowedType(string $event, User $recipient): EventType
    {
        try {
            $type = app(Registry::class)->event($event);
        } catch (InvalidArgumentException) {
            abort(404);
        }
        abort_unless(app(StaffNotificationAccess::class)->allowsPreferences($type, $recipient), 403);

        return $type;
    }

    private function noticeSaved(): void
    {
        Notification::make()->title('Настройки уведомлений сохранены')->success()->send();
    }
}
