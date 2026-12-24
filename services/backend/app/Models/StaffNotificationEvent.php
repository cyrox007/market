<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StaffNotificationEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }
}
