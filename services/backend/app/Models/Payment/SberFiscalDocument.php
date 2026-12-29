<?php

namespace App\Models\Payment;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Immutable, confirmed readback fact, not a fiscalization instruction. */
final class SberFiscalDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Подтверждённый банковский чек неизменяем.'));
        static::deleting(fn () => throw new LogicException('Нельзя удалить подтверждённый банковский чек.'));
    }
}
