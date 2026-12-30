<?php

namespace App\Filament\Resources\Correios\Schemas;

use App\Filament\Support\DecimalInput;
use App\Models\ControleCorreio;
use App\Models\Embarque;
use App\Models\Estado;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

/** Campos de createSuccess e editSedexSuccess do legado. */
class CorreioForm
{
    /** Estados do Brasil (`paises_id = 3`, o filtro do combo do legado). */
    private const BRAZIL_ID = 3;

    /** @return list<mixed> */
    public static function fields(): array
    {
        return [
            TextInput::make('destinatario')
                ->label('Destinatário')
                ->required()
                ->maxLength(255),
            Select::make('estados_id')
                ->label('Estado')
                ->required()
                ->options(fn () => Estado::query()->where('paises_id', self::BRAZIL_ID)->orderBy('nome')->pluck('nome', 'estados_id')->all()),
            TextInput::make('num_sedex')
                ->label('Número Sedex')
                ->maxLength(255),
            DatePicker::make('data_envio')
                ->label('Data Envio')
                ->default(now())
                ->required(),
            Select::make('formulario')
                ->label('Documento')
                ->options(ControleCorreio::FORM_OPTIONS)
                ->default('n')
                ->selectablePlaceholder(false)
                ->required(),
            DecimalInput::make('valor')
                ->label('Valor')
                ->minValue(0),
        ];
    }

    /** @return list<mixed> */
    public static function create(): array
    {
        return [
            ...self::fields(),
            Select::make('bookings')
                ->label('Embarque')
                ->multiple()
                ->searchable()
                ->helperText('Obrigatório quando o documento não é formulário.')
                ->getSearchResultsUsing(fn (string $search) => self::searchBookings($search))
                ->getOptionLabelsUsing(fn (array $values) => Embarque::whereIn('embarque_id', $values)->pluck('booking', 'embarque_id')->all()),
        ];
    }

    /** @return array<int, string> */
    public static function searchBookings(string $search): array
    {
        return Embarque::query()->where('booking', 'like', "%{$search}%")->orderByDesc('embarque_id')->limit(30)->pluck('booking', 'embarque_id')->all();
    }
}
