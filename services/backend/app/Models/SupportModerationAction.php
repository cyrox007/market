<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupportModerationAction extends Model
{
    protected $fillable = ['conversation_id', 'actor_id', 'action', 'label_version'];
}
