<?php

namespace App\Filament\Resources\NfseRules;

use App\Actions\Cobranca\Nfse\ServiceTaker;
use App\Actions\NfseRules\SaveNfseRule;
use App\Filament\Resources\NfseRules\Pages\ManageNfseRules;
use App\Models\FinClientsNfseRegra;
use App\Models\GrupoEmpresa;
use App\Models\Pessoa;
use App\Models\RegraDespesaCobranca;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use UnitEnum;

/** nfseRegraCliente (legado): regras de NFS-e por cliente ou grupo de empresas e operação, lidas na emissão (tomador padrão e bloqueio) pela operação do embarque; a regra do cliente prevalece sobre a do grupo. */
class NfseRuleResource extends Resource
{
    public const TAKERS = [ServiceTaker::CLIENT => 'Cliente da Reserva', ServiceTaker::BL => 'Dados do BL'];

    public const OPERATIONS = ['i' => 'Importação', 'e' => 'Exportação'];

    public const SCOPES = ['cliente' => 'Cliente', 'grupo' => 'Grupo de empresas'];

    protected static ?string $model = FinClientsNfseRegra::class;

    protected static ?string $modelLabel = 'Regra de NFS-e';

    protected static ?string $pluralModelLabel = 'Regras de NFS-e';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    protected static ?int $navigationSort = 100;

    /** security.yml do módulo (legado): credencial financial. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('financial');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('scope')
                    ->label('Aplicar a')
                    ->options(self::SCOPES)
                    ->default('cliente')
                    ->required()
                    ->live()
                    ->dehydrated(false),
                Select::make('grupo_empresa_id')
                    ->label('Grupo de empresas')
                    ->options(fn () => GrupoEmpresa::query()->orderBy('nome')->pluck('nome', 'grupo_empresa_id'))
                    ->searchable()
                    ->required(fn (Get $get) => $get('scope') === 'grupo')
                    ->visible(fn (Get $get) => $get('scope') === 'grupo')
                    ->helperText('Grupos cadastrados em Grupo de Empresas.')
                    ->columnSpanFull(),
                Select::make('ref_client')
                    ->label('Cliente')
                    ->required(fn (Get $get) => $get('scope') !== 'grupo')
                    ->visible(fn (Get $get) => $get('scope') !== 'grupo')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                        ->where('nome', 'like', "%{$search}%")
                        ->orWhere('cnpj', 'like', "%{$search}%")
                        ->orderBy('nome')
                        ->limit(30)
                        ->pluck('nome', 'pessoa_id'))
                    ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'))
                    ->columnSpanFull(),
                Select::make('impor_expor')
                    ->label('Operação')
                    ->options(self::OPERATIONS)
                    ->default('i')
                    ->required()
                    ->helperText('Cada cliente ou grupo pode ter uma regra de importação e outra de exportação. A regra do cliente prevalece sobre a do grupo. Se o cliente estiver em mais de um grupo com regra nesta operação, vale a alterada por último.')
                    // incluir para um cliente (ou grupo) e operação que já têm regra atualiza a regra (legado); só a edição pode colidir
                    ->rule(fn (?FinClientsNfseRegra $record, Get $get) => Rule::unique('fin_clients_nfse_regra', 'impor_expor')
                        ->where(fn ($query) => $get('scope') === 'grupo'
                            ? $query->where('grupo_empresa_id', $get('grupo_empresa_id'))->whereNull('ref_client')
                            : $query->where('ref_client', $get('ref_client')))
                        ->ignore($record?->getKey()), fn (?FinClientsNfseRegra $record) => $record !== null)
                    ->validationMessages(['unique' => 'Já existe regra deste cliente ou grupo para esta operação.']),
                Select::make('tomador')
                    ->label('Tomador')
                    ->options(self::TAKERS)
                    ->default(ServiceTaker::BL)
                    ->required(),
                Toggle::make('bloquear_emissao')
                    ->label('Bloquear emissão de NFSe')
                    ->inline(false),
                Textarea::make('justificativa')
                    ->label('Justificativa')
                    ->required()
                    ->minLength(3)
                    ->rows(3)
                    ->columnSpanFull(),
                Toggle::make('separar_nf_grupo_despesas')
                    ->label('Separar NFS por Grupo de Despesas')
                    ->live(),
                Select::make('expense_rules')
                    ->label('Regras de despesas')
                    ->multiple()
                    ->options(fn () => RegraDespesaCobranca::query()
                        ->orderBy('nome')
                        ->pluck('nome', 'regra_despesa_cobranca_id'))
                    ->required(fn (Get $get) => (bool) $get('separar_nf_grupo_despesas'))
                    ->visible(fn (Get $get) => (bool) $get('separar_nf_grupo_despesas')),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['client', 'group', 'updatedBy', 'expenseRules']))
            ->defaultSort(fn (Builder $query) => $query
                ->orderBy(GrupoEmpresa::select('nome')->whereColumn('grupo_empresa.grupo_empresa_id', 'fin_clients_nfse_regra.grupo_empresa_id'))
                ->orderBy(Pessoa::select('nome')->whereColumn('pessoa.pessoa_id', 'fin_clients_nfse_regra.ref_client'))
                ->orderByDesc('impor_expor'))
            ->columns([
                TextColumn::make('scope')
                    ->label('Aplica a')
                    ->state(fn (FinClientsNfseRegra $r) => $r->isGroupRule() ? 'Grupo' : 'Cliente'),
                TextColumn::make('target')
                    ->label('Cliente / Grupo')
                    ->wrap()
                    ->state(fn (FinClientsNfseRegra $r) => $r->isGroupRule() ? $r->group?->nome : $r->client?->nome)
                    ->searchable(query: fn (Builder $query, string $search) => $query
                        ->whereHas('client', fn ($c) => $c->where('nome', 'like', "%{$search}%"))
                        ->orWhereHas('group', fn ($g) => $g->where('nome', 'like', "%{$search}%"))),
                TextColumn::make('impor_expor')
                    ->label('Operação')
                    ->formatStateUsing(fn ($state) => self::OPERATIONS[$state] ?? $state),
                TextColumn::make('tomador')
                    ->label('Tomador')
                    ->wrap()
                    ->formatStateUsing(fn ($state) => self::TAKERS[$state] ?? $state),
                IconColumn::make('bloquear_emissao')
                    ->label('Bloqueia emissão')
                    ->boolean(),
                TextColumn::make('expenseRules.nome')
                    ->label('NFS por grupo de despesas')
                    ->badge()
                    ->placeholder('—'),
                TextColumn::make('justificativa')
                    ->label('Justificativa')
                    ->limit(60)
                    ->wrap(),
                TextColumn::make('updatedBy.nome')
                    ->label('Atualizado por')
                    ->description(fn (FinClientsNfseRegra $r) => $r->updated_at?->format('d/m/Y H:i')),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data, FinClientsNfseRegra $record) => [
                        ...$data,
                        'scope' => $record->isGroupRule() ? 'grupo' : 'cliente',
                        'expense_rules' => $record->expenseRules()->pluck('regra_despesa_cobranca.regra_despesa_cobranca_id')->all(),
                    ])
                    ->using(fn (FinClientsNfseRegra $record, array $data) => app(SaveNfseRule::class)($data, auth()->id(), $record)),
                DeleteAction::make()
                    ->before(fn (FinClientsNfseRegra $record) => $record->expenseRules()->detach()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageNfseRules::route('/'),
        ];
    }
}
