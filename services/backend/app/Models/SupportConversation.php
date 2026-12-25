<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SupportConversation extends Model
{
    protected $fillable = ['owner_id', 'guest_digest', 'guest_contact', 'creation_key', 'state', 'assigned_to', 'customer_read_id', 'manager_read_id', 'last_customer_id', 'last_manager_id', 'review_required', 'previous_state', 'spam_at', 'purged_at', 'last_message_at'];
    protected $hidden = ['guest_digest', 'guest_contact', 'creation_key'];
    protected function casts(): array { return ['guest_contact' => 'encrypted:array', 'owner_id' => 'integer', 'assigned_to' => 'integer', 'customer_read_id' => 'integer', 'manager_read_id' => 'integer', 'last_customer_id' => 'integer', 'last_manager_id' => 'integer', 'review_required' => 'boolean', 'spam_at' => 'datetime', 'purged_at' => 'datetime', 'last_message_at' => 'datetime']; }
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
    public function trainingSample(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(SupportTrainingSample::class, 'conversation_id'); }
}
