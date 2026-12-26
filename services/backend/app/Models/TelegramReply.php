<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramReply extends Model
{
    protected $fillable = ['dialogue_id', 'update_record_id', 'revision', 'method', 'parameters', 'state', 'attempts', 'available_at', 'expires_at', 'lease_until', 'lease_token', 'reason'];
    protected $hidden = ['parameters', 'lease_token'];
    protected function casts(): array
    {
        return ['parameters' => 'encrypted:array', 'revision' => 'integer', 'available_at' => 'datetime', 'expires_at' => 'datetime', 'lease_until' => 'datetime'];
    }
}
