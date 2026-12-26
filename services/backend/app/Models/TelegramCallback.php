<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramCallback extends Model
{
    public $timestamps = false;
    protected $fillable = ['dialogue_id', 'digest', 'revision', 'action', 'message_id', 'expires_at', 'arguments'];
    protected $hidden = ['digest', 'arguments'];
    protected function casts(): array { return ['expires_at' => 'datetime', 'revision' => 'integer', 'arguments' => 'encrypted:array']; }
}
