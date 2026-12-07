<?php

namespace App\Filament\Resources\Agents\Schemas;

use App\Actions\AgentDirectory\SaveCourierCost;
use App\Models\CmnCurrency;
use App\Models\Pessoa;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;

/** agente/show (legado): os detalhes do agente, a validade no Mercante e os custos de courier (DMF e agente). */
class AgentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Detalhes do Agente')
                    ->columns(2)
                    ->columnSpanFull()
                    ->headerActions([
                        Action::make('mercante')
                            ->label('Validade Mercante')
                            ->icon('heroicon-o-calendar')
                            ->link()
                            ->fillForm(fn (Pessoa $record) => ['data_validade_mercante' => $record->data_validade_mercante])
                            ->schema([
                                DatePicker::make('data_validade_mercante')
                                    ->label('Data Validade Mercante'),
                            ])
                            ->action(fn (Pessoa $record, array $data) => $record->forceFill(['data_validade_mercante' => $data['data_validade_mercante']])->save()),
                    ])
                    ->schema([
                        TextEntry::make('nome')
                            ->label('Nome'),
                        TextEntry::make('countries')
                            ->label('País')
                            ->state(fn (Pessoa $record) => $record->agentCountries()->with('country')->get()->pluck('country.nome')->filter()->all())
                            ->listWithLineBreaks()
                            ->placeholder('O agente não está associado a nenhum país'),
                        TextEntry::make('razao_social')
                            ->label('Razão Social')
                            ->placeholder('-'),
                        TextEntry::make('endereco')
                            ->label('Endereço')
                            ->placeholder('-'),
                        TextEntry::make('domain')
                            ->label('Domínio')
                            ->placeholder('-'),
                        TextEntry::make('cnpj')
                            ->label('CNPJ - NIF')
                            ->placeholder('-'),
                        TextEntry::make('fone1')
                            ->label('Telefone')
                            ->placeholder('-'),
                        TextEntry::make('network')
                            ->label('Network')
                            ->state(fn (Pessoa $record) => DB::table('network')->where('network_id', $record->network_id)->value('nome'))
                            ->placeholder('-'),
                        TextEntry::make('fax')
                            ->label('Fax')
                            ->placeholder('-'),
                        TextEntry::make('dteCadastro')
                            ->label('Data do Cadastro')
                            ->date('d/m/Y')
                            ->placeholder('-'),
                        TextEntry::make('url')
                            ->label('Site')
                            ->placeholder('-'),
                        TextEntry::make('dteMovimentacao')
                            ->label('Data Atualização')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('-'),
                        TextEntry::make('consignar_mbl')
                            ->label('Consignar MBL para')
                            ->formatStateUsing(fn (?string $state) => nl2br(e($state)))
                            ->html()
                            ->placeholder('-'),
                        TextEntry::make('data_validade_mercante')
                            ->label('Data Validade Mercante')
                            ->date('d/m/Y')
                            ->placeholder('N/D'),
                    ]),
                Section::make('Custos de Courier')
                    ->key('courier')
                    ->columns(2)
                    ->columnSpanFull()
                    ->headerActions([
                        self::editCourierCost(SaveCourierCost::DMF, 'Custo Courier DMF'),
                        self::editCourierCost(SaveCourierCost::AGENT, 'Custo Courier Agente'),
                    ])
                    ->schema([
                        self::courierCost(SaveCourierCost::DMF, 'Custo Courier DMF'),
                        self::courierCost(SaveCourierCost::AGENT, 'Custo Courier Agente'),
                    ]),
            ]);
    }

    /** O custo com a moeda e, abaixo, quem atualizou e quando. */
    private static function courierCost(string $side, string $label): TextEntry
    {
        return TextEntry::make("custo_courier_{$side}")
            ->label($label)
            ->formatStateUsing(fn ($state, Pessoa $record) => trim(CmnCurrency::query()->whereKey($record->{"moeda_custo_courier_{$side}_id"})->value('symbol').' '.number_format((float) $state, 2, ',', '.')))
            ->placeholder('N/D')
            ->helperText(function (Pessoa $record) use ($side) {
                $updatedAt = $record->{"updated_at_custo_courier_{$side}"};
                $user = DB::table('usuario')->where('usuario_id', $record->{"updated_by_custo_courier_{$side}"})->value('nome');

                return $updatedAt ? 'Atualizado por '.($user ?? 'N/D').' em '.date('d/m/Y H:i', strtotime($updatedAt)) : null;
            });
    }

    private static function editCourierCost(string $side, string $label): Action
    {
        return Action::make("courier_{$side}")
            ->label($label)
            ->icon('heroicon-o-pencil-square')
            ->link()
            ->fillForm(fn (Pessoa $record) => [
                'currency' => $record->{"moeda_custo_courier_{$side}_id"},
                'value' => $record->{"custo_courier_{$side}"},
            ])
            ->schema([
                Select::make('currency')
                    ->label('Moeda')
                    ->options(fn () => CmnCurrency::orderBy('name')->pluck('symbol', 'id')),
                TextInput::make('value')
                    ->label('Valor')
                    ->numeric()
                    ->step(0.01),
            ])
            ->action(fn (Pessoa $record, array $data) => app(SaveCourierCost::class)(
                $record,
                $side,
                filled($data['currency']) ? (int) $data['currency'] : null,
                filled($data['value']) ? (float) $data['value'] : null,
                (int) auth()->id(),
            ));
    }
}
