<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CustomerNotificationDelivery extends Model
{
    protected $fillable = ['event_id', 'channel', 'recipient_key', 'contact_digest', 'state', 'attempts', 'available_at', 'lease_token', 'lease_until', 'attempt_started_at', 'reason', 'sent_at'];

    protected $hidden = ['recipient_key', 'contact_digest', 'lease_token'];

    protected function casts(): array
    {
        return ['available_at' => 'datetime', 'lease_until' => 'datetime', 'attempt_started_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(CustomerNotificationEvent::class, 'event_id');
    }
}
