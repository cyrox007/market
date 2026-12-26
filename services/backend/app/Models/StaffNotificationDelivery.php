<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class StaffNotificationDelivery extends Model
{
    protected $guarded = [];

    protected $hidden = ['recipient_key'];
}
