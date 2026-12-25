<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupportTrainingSample extends Model
{
    protected $primaryKey = 'conversation_id';
    public $incrementing = false;
    protected $fillable = ['conversation_id', 'spam', 'features', 'version', 'trained_at'];
    protected $hidden = ['features'];
    protected function casts(): array { return ['spam' => 'boolean', 'features' => 'array', 'trained_at' => 'datetime']; }
}
