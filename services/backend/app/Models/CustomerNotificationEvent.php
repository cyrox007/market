<?php

namespace App\Models;

use App\Models\Order\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CustomerNotificationEvent extends Model
{
    protected $fillable = ['event_key', 'type', 'schema_version', 'owner_id', 'order_id', 'title', 'body', 'old_status', 'new_status', 'occurred_at', 'read_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'read_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(CustomerNotificationDelivery::class, 'event_id');
    }

    public function scopeVisibleTo(Builder $query, int $owner): Builder
    {
        return $query->where('owner_id', $owner)
            ->whereHas('order', fn (Builder $order) => $order->where('user_id', $owner));
    }
}
