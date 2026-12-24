<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupportMessage extends Model
{
    protected $fillable = ['conversation_id', 'author', 'sender_id', 'nonce', 'body', 'risk_score', 'risk_reasons', 'features'];
    protected $hidden = ['features', 'risk_reasons', 'risk_score', 'sender_id', 'nonce'];
    protected function casts(): array { return ['sender_id' => 'integer', 'risk_reasons' => 'array', 'features' => 'array']; }
}
