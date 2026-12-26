<?php

namespace App\Services\StaffNotifications;

use App\Filament\Resources\SupportConversations\SupportConversationResource;
use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

abstract class SupportEvent implements BatchAuthorizesStaffNotifications, LinksStaffNotificationTarget, MailStaffNotificationEvent, ConfiguresStaffNotificationPreferences
{
    abstract protected function title(): string;
    abstract protected function mailCode(): string;
    public function definition(): array
    {
        return ['title' => $this->title(), 'description' => 'Обращения покупателей в магазин.', 'category' => 'Обращения покупателей',
            'channels' => ['mail' => false], 'inbox' => true, 'subscribed' => true, 'action' => 'Открыть обращение'];
    }
    public function allowsPreferences(User $user): bool
    {
        return Gate::forUser($user)->allows('viewAny', SupportConversation::class)
            && $user->can('view support_conversations') && $user->can('update support_conversations');
    }
    public function payload(array $input): array
    {
        $id = $input['conversation_id'] ?? null;
        if (! is_int($id) || $id <= 0) { throw new InvalidArgumentException('Некорректный идентификатор обращения.'); }
        $generation = $input['generation'] ?? 0;
        if (! is_int($generation) || $generation < 0) { throw new InvalidArgumentException('Некорректный цикл обработки обращения.'); }
        return ['conversation_id' => $id, 'generation' => $generation];
    }
    public function recipients(array $payload): iterable
    {
        yield from User::query()->staffCandidates()->with(['permissions', 'roles.permissions'])->lazyById(200);
    }
    public function allows(User $user, array $payload): bool
    {
        if (! $this->allowsPreferences($user)) { return false; }
        $conversation = $this->scope()->find($payload['conversation_id'] ?? 0);
        return $conversation && $this->matchesGeneration($conversation,$payload) && $this->allowsConversation($user,$conversation);
    }
    public function allowedEventIds(User $user, Collection $events): array
    {
        if (! $this->allowsPreferences($user)) { return []; }
        $ids = $events->map(fn ($event) => $event->payload['conversation_id'] ?? null)->filter()->unique();
        $visible = $this->scope()->whereKey($ids->all())->get()->keyBy('id');
        return $user->withPermissionDefinitions(fn () => $events->filter(function ($event) use ($visible, $user): bool {
            $row = $visible->get($event->payload['conversation_id'] ?? null);
            return $row && $this->matchesGeneration($row,$event->payload) && $this->allowsConversation($user,$row);
        })->keys()->all());
    }
    public function message(array $payload): array
    {
        return ['title' => $this->title(), 'body' => 'Откройте переписку для обработки обращения.'];
    }
    public function mailMessage(array $payload): ?array
    {
        return ['template' => $this->mailCode(), 'variables' => []];
    }
    public function target(array $payload): ?StaffNotificationTarget
    {
        $id = $payload['conversation_id'] ?? null;
        return is_int($id) && $id > 0 ? new StaffNotificationTarget(SupportConversationResource::class, $id, 'view', [],
            recipientQuery: fn (User $recipient): Builder => $this->scope()->where('moderation_generation',(int)($payload['generation'] ?? 0))) : null;
    }
    protected function scope(): Builder { return SupportConversation::query()->ordinaryQueue(); }
    protected function allowsConversation(User $user,SupportConversation $row): bool { return Gate::forUser($user)->allows('view',$row) && Gate::forUser($user)->allows('update',$row); }
    private function matchesGeneration(SupportConversation $row,array $payload): bool { return (int)$row->moderation_generation === (int)($payload['generation'] ?? 0); }
}
