<?php

namespace App\Livewire;

use App\Models\User;
use App\Services\StaffNotifications\StaffNotificationAccess;
use App\Services\StaffNotifications\StaffNotificationInbox;
use App\Services\StaffNotifications\StaffNotifications;
use Filament\Enums\DatabaseNotificationsPosition;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class StaffNotificationCenter extends Component
{
    #[Locked]
    public ?DatabaseNotificationsPosition $position = null;

    #[Locked]
    public int $badge = 0;

    // The browser may defer a close until its next Livewire request. Only openCenter may open it.
    public bool $opened = false;

    #[Locked]
    public bool $unreadOnly = false;

    /** @var ?array{created_at:string,id:string} */
    #[Locked]
    public ?array $before = null;

    /** @var ?array{created_at:string,id:string} */
    #[Locked]
    public ?array $next = null;

    public function mount(): void
    {
        $this->badge = $this->inbox()->unreadCountFor($this->recipient());
    }

    public function openCenter(): void
    {
        $this->syncBadge($this->recipient());
        $this->resetCenter();
        $this->opened = true;
        $this->dispatch('open-modal', id: 'staff-notifications-center');
    }

    public function updatingOpened(mixed $value): void
    {
        abort_unless($value === false, 404);
    }

    public function updatedOpened(): void
    {
        $this->resetCenter();
    }

    public function showMore(): void
    {
        $this->recipient();
        abort_unless($this->opened, 404);

        if ($this->next !== null) {
            $this->before = $this->next;
        }
    }

    public function showLatest(): void
    {
        $this->recipient();
        abort_unless($this->opened, 404);
        $this->before = null;
    }

    public function toggleUnread(): void
    {
        $this->recipient();
        abort_unless($this->opened, 404);
        $this->unreadOnly = ! $this->unreadOnly;
        $this->before = null;
    }

    public function markRead(string $id): void
    {
        $recipient = $this->recipient();
        abort_unless(Str::isUuid($id) && app(StaffNotifications::class)->markRead($recipient, $id), 404);
        $this->syncBadge($recipient);
    }

    public function markAllRead(): void
    {
        $recipient = $this->recipient();
        $this->inbox()->markAllRead($recipient);
        $this->before = null;
        $this->syncBadge($recipient);
    }

    public function openTarget(string $id): void
    {
        $recipient = $this->recipient();
        abort_unless(Str::isUuid($id), 404);
        $url = $this->inbox()->targetUrlFor($recipient, $id);
        abort_unless($url !== null, 404);

        $this->resetCenter();
        $this->redirect($url);
    }

    public function render(): View
    {
        $recipient = $this->recipient();
        $notifications = collect();
        $targetTypes = [];
        if ($this->opened) {
            $page = $this->inbox()->pageFor($recipient, 20, $this->unreadOnly, $this->before);
            $notifications = $page['notifications'];
            $this->next = $page['next'];
            foreach ($notifications->pluck('type')->unique() as $type) {
                $targetTypes[$type] = $this->inbox()->targetLabel($type);
            }
        }

        return view('livewire.staff-notification-center', compact('notifications', 'targetTypes'));
    }

    private function resetCenter(): void
    {
        $this->opened = false;
        $this->unreadOnly = false;
        $this->before = null;
        $this->next = null;
    }

    private function recipient(): User
    {
        $user = auth('web')->user();
        abort_unless($user instanceof User, 401);
        $recipient = app(StaffNotificationAccess::class)->freshRecipient($user);
        abort_unless($recipient !== null, 403);

        return $recipient;
    }

    private function inbox(): StaffNotificationInbox
    {
        return app(StaffNotificationInbox::class);
    }

    private function syncBadge(User $recipient): void
    {
        $this->badge = $this->inbox()->unreadCountFor($recipient);
        $this->dispatch('staff-notification-count-updated', count: $this->badge);
    }
}
