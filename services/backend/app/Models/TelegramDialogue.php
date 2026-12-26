<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramDialogue extends Model
{
    protected $fillable = ['bot_id', 'profile', 'chat_id', 'revision', 'last_update_id', 'stage', 'region_id', 'cart_id', 'reservation_owner', 'context', 'checkout_context', 'checkout_expires_at', 'last_order_number'];
    protected $hidden = ['chat_id', 'cart_id', 'reservation_owner', 'context', 'checkout_context', 'checkout_expires_at', 'last_order_number'];
    protected function casts(): array
    {
        return ['bot_id' => 'integer', 'chat_id' => 'integer', 'revision' => 'integer', 'last_update_id' => 'integer', 'region_id' => 'integer', 'cart_id' => 'integer', 'context' => 'encrypted:array', 'checkout_context' => 'encrypted:array', 'checkout_expires_at' => 'datetime'];
    }
}
