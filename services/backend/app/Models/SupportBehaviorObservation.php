<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Только последний диагностический снимок, не решение о модерации. */
final class SupportBehaviorObservation extends Model
{
    protected $primaryKey = 'conversation_id';

    public $incrementing = false;

    protected $fillable = ['conversation_id', 'message_id', 'source_type', 'feature_version', 'signals', 'expires_at'];

    protected $hidden = ['conversation_id', 'message_id', 'source_type', 'feature_version', 'signals', 'expires_at', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return ['conversation_id' => 'integer', 'message_id' => 'integer', 'feature_version' => 'integer',
            'signals' => 'array', 'expires_at' => 'datetime'];
    }
}
