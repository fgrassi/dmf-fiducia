<?php

namespace App\Filament\Resources\Agents\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

/** agente/edit (legado): o nome só o diretor altera; consignar MBL, o diretor ou docs; CNPJ, o diretor ou financeiro. */
class AgentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('nome')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255)
                            ->disabled(fn () => ! auth()->user()?->hasLegacyCredential('director')),
                        Textarea::make('endereco')
                            ->label('Endereço')
                            ->rows(3)
                            ->maxLength(255),
                        TextInput::make('razao_social')
                            ->label('Razão Social')
                            ->required()
                            ->maxLength(255),
                        Textarea::make('consignar_mbl')
                            ->label('Consignar MBL para')
                            ->rows(3)
                            ->disabled(fn () => ! auth()->user()?->hasLegacyCredential(['director', 'docs'])),
                        TextInput::make('domain')
                            ->label('Domínio')
                            ->helperText('Parte final dos endereços de email, depois do "@"')
                            ->maxLength(255),
                        TextInput::make('cnpj')
                            ->label('CNPJ - NIF')
                            ->maxLength(255)
                            ->disabled(fn () => ! auth()->user()?->hasLegacyCredential(['director', 'financial'])),
                        TextInput::make('fone1')
                            ->label('Telefone')
                            ->maxLength(20),
                        Select::make('network_id')
                            ->label('Network')
                            ->options(fn () => DB::table('network')->orderBy('nome')->pluck('nome', 'network_id'))
                            ->searchable()
                            ->createOptionForm([
                                TextInput::make('nome')
                                    ->label('Network')
                                    ->required()
                                    ->maxLength(255),
                            ])
                            ->createOptionUsing(fn (array $data) => DB::table('network')->insertGetId(['nome' => $data['nome']], 'network_id')),
                        TextInput::make('fax')
                            ->label('Fax')
                            ->maxLength(20),
                        TextInput::make('url')
                            ->label('Site')
                            ->maxLength(255),
                        Select::make('histCompleto')
                            ->label('Receber Históricos Completos?')
                            ->options([
                                'false' => 'Não',
                                'true' => 'Sim',
                            ])
                            ->required(),
                    ]),
            ]);
    }
}
