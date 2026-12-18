<?php

namespace App\Models\Traits;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

trait InvalidatesFulfillment
{
    public static function bootInvalidatesFulfillment(): void
    {
        $invalidate = function (): void {
            $revision = (string) Str::uuid();
            Cache::forever('pricing_revision:all', $revision);
            Cache::forever('fulfillment_revision', $revision); // Legacy consumers.
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }
}
