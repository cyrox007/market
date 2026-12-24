<?php

namespace App\Models\Payment;

use Illuminate\Database\Eloquent\Model;

final class FiscalSettings extends Model
{
    protected $guarded = [];

    protected $hidden = ['settings'];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array'];
    }
}
