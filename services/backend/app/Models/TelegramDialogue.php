<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramDialogue extends Model
{
    protected $fillable = ['bot_id', 'profile', 'chat_id', 'revision', 'last_update_id', 'stage'];
    protected $hidden = ['chat_id'];
    protected function casts(): array
    {
        return ['bot_id' => 'integer', 'chat_id' => 'integer', 'revision' => 'integer', 'last_update_id' => 'integer'];
    }
}
