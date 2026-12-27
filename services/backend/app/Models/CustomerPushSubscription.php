<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class CustomerPushSubscription extends Model
{
    protected $fillable = ['user_id', 'device_digest', 'endpoint_digest', 'generation', 'vapid_digest', 'endpoint', 'public_key', 'auth_token', 'expires_at', 'consented_at'];
    protected $hidden = ['device_digest', 'endpoint_digest', 'generation', 'vapid_digest', 'endpoint', 'public_key', 'auth_token'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'endpoint' => 'encrypted', 'public_key' => 'encrypted', 'auth_token' => 'encrypted',
            'expires_at' => 'datetime', 'consented_at' => 'datetime'];
    }
}
