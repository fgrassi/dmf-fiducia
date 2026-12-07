<?php

namespace App\Filament\Resources\Correios\Schemas;

use App\Models\ControleCorreio;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/** showSuccess do legado: dados do Sedex. */
class CorreioInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Sedex')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('destinatario')->label('Destinatário'),
                        TextEntry::make('num_sedex')->label('Número Sedex'),
                        TextEntry::make('estado.nome')->label('Estado'),
                        TextEntry::make('data_envio')->label('Data de Envio')->date('d/m/Y'),
                        TextEntry::make('formulario')
                            ->label('Documento')
                            ->formatStateUsing(fn (?string $state) => ControleCorreio::FORM_OPTIONS[$state] ?? ''),
                        TextEntry::make('valor')->label('Valor')->numeric(2, ',', '.'),
                    ]),
            ]);
    }
}
