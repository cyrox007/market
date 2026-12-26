<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramUpdate extends Model
{
    public $timestamps = false;
    protected $fillable = ['bot_id', 'update_id', 'received_at'];
    protected function casts(): array { return ['received_at' => 'datetime']; }
}
