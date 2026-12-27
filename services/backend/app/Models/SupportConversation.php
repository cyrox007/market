<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SupportConversation extends Model
{
    protected $fillable = ['owner_id', 'guest_digest', 'guest_contact', 'creation_key', 'state', 'assigned_to', 'customer_read_id', 'manager_read_id', 'last_customer_id', 'last_manager_id', 'review_required', 'moderation_state', 'moderation_generation', 'moderation_reason_codes', 'review_started_at', 'review_escalated_at', 'previous_state', 'spam_at', 'purged_at', 'last_message_at'];
    protected $hidden = ['guest_digest', 'guest_contact', 'creation_key', 'moderation_reason_codes'];
    protected function casts(): array { return ['guest_contact' => 'encrypted:array', 'owner_id' => 'integer', 'assigned_to' => 'integer', 'customer_read_id' => 'integer', 'manager_read_id' => 'integer', 'last_customer_id' => 'integer', 'last_manager_id' => 'integer', 'review_required' => 'boolean', 'moderation_generation' => 'integer', 'moderation_reason_codes' => 'array', 'review_started_at' => 'datetime', 'review_escalated_at' => 'datetime', 'spam_at' => 'datetime', 'purged_at' => 'datetime', 'last_message_at' => 'datetime']; }
    public const MODERATION_NORMAL = 'normal';
    public const MODERATION_WARNING = 'warning';
    public const MODERATION_REVIEW = 'review';
    public const MODERATION_QUARANTINE = 'quarantine';

    public function isRestricted(): bool
    {
        return in_array($this->moderation_state, [self::MODERATION_REVIEW, self::MODERATION_QUARANTINE], true);
    }
    public function customerState(): string
    {
        return $this->moderation_state === self::MODERATION_QUARANTINE || $this->state === 'spam' ? 'closed' : $this->state;
    }
    public function scopeOrdinaryQueue(Builder $query): Builder
    {
        return $query->whereNull('purged_at')->whereIn('moderation_state',[self::MODERATION_NORMAL,self::MODERATION_WARNING]);
    }
    public function scopeVisibleToStaff(Builder $query, User $user): Builder
    {
        return $user->can('moderate support_conversations') ? $query : $query->ordinaryQueue();
    }
    public function scopeQueue(Builder $query, string $queue): Builder
    {
        return match($queue) {
            'review' => $query->where('moderation_state',self::MODERATION_REVIEW)->whereNull('purged_at'),
            'quarantine' => $query->where('moderation_state',self::MODERATION_QUARANTINE),
            'closed' => $query->ordinaryQueue()->where('state','closed'),
            default => $query->ordinaryQueue()->whereIn('state',['new','in_progress']),
        };
    }
    public function queueName(): string
    {
        return match($this->moderation_state) {
            self::MODERATION_REVIEW => 'review',
            self::MODERATION_QUARANTINE => 'quarantine',
            default => $this->state === 'closed' ? 'closed' : 'inbox',
        };
    }
    public function lastCustomerMessage(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(SupportMessage::class,'last_customer_id'); }
    public function moderationActions(): HasMany { return $this->hasMany(SupportModerationAction::class, 'conversation_id'); }
    public function owner(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(User::class, 'owner_id'); }
    public function customerType(): string
    {
        return $this->owner_id !== null ? 'Покупатель' : ($this->guest_digest !== null ? 'Гость' : 'Не идентифицирован');
    }
    public function messages(): HasMany { return $this->hasMany(SupportMessage::class, 'conversation_id'); }
    public function scopeCustomer(Builder $q, ?int $owner, ?string $guest): Builder
    {
        $q->whereNull('purged_at');
        if ($owner !== null) { return $q->where('owner_id', $owner); }
        return $guest !== null ? $q->whereNull('owner_id')->where('guest_digest', $guest) : $q->whereRaw('1 = 0');
    }
    public function datasetSample(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(SupportDatasetSample::class, 'conversation_id'); }
    public function trainingSample(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(SupportTrainingSample::class, 'conversation_id'); }
}
