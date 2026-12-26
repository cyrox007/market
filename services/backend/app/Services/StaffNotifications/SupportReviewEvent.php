<?php
namespace App\Services\StaffNotifications;

use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class SupportReviewEvent extends SupportEvent
{
    public const CODE = 'support.review';
    public function code(): string { return self::CODE; }
    protected function title(): string { return 'Обращение требует проверки'; }
    protected function mailCode(): string { return ''; }
    public function definition(): array
    {
        return ['title'=>$this->title(),'description'=>'Отдельная очередь модерации обращений.',
            'category'=>'Модерация обращений','channels'=>[],'inbox'=>true,'subscribed'=>true,'action'=>'Открыть проверку'];
    }
    public function allowsPreferences(User $user): bool
    {
        return Gate::forUser($user)->allows('viewAny',SupportConversation::class)
            && $user->can('view support_conversations') && $user->can('moderate support_conversations');
    }
    protected function scope(): Builder { return SupportConversation::query()->queue('review'); }
    protected function allowsConversation(User $user,SupportConversation $row): bool { return Gate::forUser($user)->allows('moderate',$row); }
    public function message(array $payload): array { return ['title'=>$this->title(),'body'=>'Откройте очередь проверки и примите решение.']; }
    public function mailMessage(array $payload): ?array { return null; }
}
