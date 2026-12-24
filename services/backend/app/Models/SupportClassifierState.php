<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class SupportClassifierState extends Model
{
    public $incrementing = false;
    protected $table = 'support_classifier_state';
    protected $fillable = ['id', 'statistics', 'version'];
    protected $hidden = ['statistics'];
    protected function casts(): array { return ['statistics' => 'array']; }
}
