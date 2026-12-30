<?php

namespace App\Filament\Support;

use Filament\Forms\Components\TextInput;

/**
 * Campo de valor no formato brasileiro (trocaVirgula no legado). O <input type="number"> do numeric() lia "1.234,56" como
 * 1.23456 sem avisar, conforme o idioma do navegador.
 */
class DecimalInput
{
    public static function make(string $name): TextInput
    {
        return TextInput::make($name)
            ->inputMode('decimal')
            ->rule('numeric')
            ->formatStateUsing(fn ($state) => self::format($state))
            ->mutateStateForValidationUsing(fn ($state) => self::parse($state))
            ->dehydrateStateUsing(fn ($state) => self::parse($state));
    }

    /** O valor como se digita. Usado também no $set, que não passa pelo formatStateUsing. */
    public static function format(mixed $value): mixed
    {
        return is_numeric($value) ? str_replace('.', ',', (string) $value) : $value;
    }

    /**
     * "1.234,56", "1234,56" e "1.500" como no legado; "1500.50" continua sendo decimal. Devolve float, como o numeric()
     * entregava; o que for ambíguo ("1,234.56") volta como veio e a regra numeric recusa.
     */
    public static function parse(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        if (preg_match('/^-?(\d+|\d{1,3}(\.\d{3})+),\d+$|^-?[1-9]\d{0,2}(\.\d{3})+$/', $value)) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        }

        return match (true) {
            $value === '' => null,
            is_numeric($value) => (float) $value,
            default => $value,
        };
    }

    /** Para contas feitas enquanto se digita ($get), antes da validação. */
    public static function toFloat(mixed $value): float
    {
        return (float) self::parse($value);
    }
}
