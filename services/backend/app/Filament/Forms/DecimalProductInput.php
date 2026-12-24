<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\TextInput;

final class DecimalProductInput extends TextInput
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->rule('numeric')
            ->inputMode('decimal')
            ->mutateStateForValidationUsing(self::normalize(...))
            ->dehydrateStateUsing(self::normalize(...));
    }

    private static function normalize(mixed $state): mixed
    {
        return is_string($state) ? str_replace(',', '.', trim($state)) : $state;
    }
}
