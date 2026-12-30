<?php

namespace App\Filament\Resources\CotacoesImpo\Schemas;

use App\Actions\CotacaoImpo\QuotationWarnings;
use App\Filament\Resources\Embarques\Schemas\EmbarqueForm;
use App\Filament\Support\DecimalInput;
use App\Filament\Support\ReportFields;
use App\Models\Armador;
use App\Models\CotacaoImpo;
use App\Models\Pessoa;
use App\Models\Porto;
use App\Models\TipoContainer;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/** cotacaoImpo/index e show (legado): o formulário de criação e de edição, com as listas e os avisos das telas do legado. */
class CotacaoImpoForm
{
    private const YES_NO = ['s' => 'SIM', 'n' => 'NÃO'];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Partes')
                    ->columns(3)
                    ->schema([
                        self::client(),
                        self::seller(),
                        TextInput::make('fatura')
                            ->label('Ref. Cliente')
                            ->maxLength(255),
                        self::carrier(),
                        ReportFields::carrier('coloader_id', 'Coloader'),
                        self::agent(),
                        Toggle::make('mostra_armador')
                            ->label('Mostrar o armador no PDF')
                            ->default(true),
                        Textarea::make('ctt_agente')
                            ->label('Contato do Agente')
                            ->helperText('Esse cliente exige que o contato do agente seja informado.')
                            // Na edição o contato já gravado continua visível, mesmo que o cadastro não exija mais.
                            ->visible(fn (Get $get, ?CotacaoImpo $record) => self::requiresAgentContact($get('pessoa_id')) || filled($record?->ctt_agente))
                            ->required(fn (Get $get) => self::requiresAgentContact($get('pessoa_id')))
                            ->maxLength(255)
                            ->columnSpan(2),
                    ]),
                Section::make('Rota e condições')
                    ->columns(3)
                    ->schema([
                        self::port('porto_origem_id', 'Porto Origem'),
                        self::port('porto_destino_id', 'Porto Destino')
                            ->live()
                            ->helperText(fn ($state) => self::lines([$state ? app(QuotationWarnings::class)->destinationPort((int) $state) : null])),
                        Select::make('incoterm_id')
                            ->label('Incoterm')
                            ->required()
                            ->options(fn () => DB::table('incoterm')->orderBy('nome')->pluck('nome', 'incoterm_id')),
                        self::integer('transit_time', 'Transit Time')
                            ->required(),
                        self::integer('free_time', 'Free Time'),
                        TextInput::make('frequencia')
                            ->label('Frequência')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('transbordo')
                            ->label('Transbordo')
                            ->helperText('Se não houver, informe "DIRETO".')
                            ->required()
                            ->maxLength(255),
                        DatePicker::make('validade')
                            ->label('Validade Inicial (De)'),
                        DatePicker::make('validade_max')
                            ->label('Validade Máxima (Até)')
                            ->required(),
                    ]),
                Section::make('Carga e PDF')
                    ->columns(3)
                    ->schema([
                        Select::make('equipamentos')
                            ->label('Equipamentos')
                            ->visibleOn('create')
                            ->multiple()
                            ->required()
                            ->options(fn () => TipoContainer::query()->where('tipo_embarque', 'm')->orderBy('nome')->pluck('nome', 'tipo_container_id')),
                        self::measure('peso', 'Peso (toneladas)'),
                        self::measure('volume', 'Volume (m³)'),
                        self::integer('qtd_bl', 'Quantidade de BLs')
                            ->default(1),
                        Select::make('mostra_somatorio')
                            ->label('Mostrar somatório')
                            ->options(self::YES_NO)
                            ->default('n')
                            ->required()
                            ->selectablePlaceholder(false),
                        Select::make('mostra_somatorio_iof')
                            ->label('Mostrar somatório IOF')
                            ->options(self::YES_NO)
                            ->default('s')
                            ->required()
                            ->selectablePlaceholder(false),
                        Toggle::make('exibir_cliente')
                            ->label('Liberar para o cliente')
                            ->visibleOn('edit'),
                        Textarea::make('observacao')
                            ->label('Observações')
                            ->rows(5)
                            ->maxLength(65000)
                            ->columnSpanFull(),
                    ]),
                Section::make('Equipamentos')
                    ->visibleOn('edit')
                    ->description('Equipamento novo importa os valores das matrizes. Remover um equipamento apaga as despesas dele, e mudar o IMO reimporta a matriz do armador.')
                    ->schema([
                        self::equipmentRows(),
                    ]),
            ]);
    }

    private static function equipmentRows(): Repeater
    {
        return Repeater::make('equipamentos_linhas')
            ->hiddenLabel()
            ->columns(3)
            ->defaultItems(0)
            ->reorderable(false)
            ->addActionLabel('Adicionar equipamento')
            ->deleteAction(fn (Action $action) => $action
                ->requiresConfirmation()
                ->modalHeading('Tem certeza que deseja remover este equipamento?')
                ->modalDescription('Ao salvar, todas as despesas relacionadas a ele serão removidas.'))
            ->schema([
                Hidden::make('salvo'),
                Select::make('tipo_container_id')
                    ->label('Tipo de Container')
                    ->required()
                    ->distinct()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                    // Trocar o tipo de um equipamento salvo apagaria as despesas dele sem aviso: remove-se e adiciona-se outro.
                    ->disabled(fn (Get $get) => (bool) $get('salvo'))
                    ->dehydrated()
                    ->options(fn (?CotacaoImpo $record) => TipoContainer::query()
                        ->where('tipo_embarque', 'm')
                        ->orWhereIn('tipo_container_id', $record?->equipamentos()->pluck('tipo_container_id')->all() ?? [])
                        ->orderBy('nome')
                        ->pluck('nome', 'tipo_container_id')),
                self::integer('quantidade', 'Quantidade')
                    ->required()
                    ->default(1),
                Toggle::make('flag_imo')
                    ->label('IMO')
                    ->inline(false),
            ]);
    }

    /** pessoa/ajax: primeiro os nomes que começam com o termo. */
    private static function client(): Select
    {
        return Select::make('pessoa_id')
            ->label('Cliente')
            ->required()
            ->searchable()
            ->live()
            ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                ->where('nome', 'like', "%{$search}%")
                ->orderByRaw('case when nome like ? then 0 else 1 end', ["{$search}%"])
                ->orderBy('nome')
                ->limit(30)
                ->pluck('nome', 'pessoa_id'))
            ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'))
            // O armador permitido e a exigência do contato dependem do cliente. Na edição, o que continua valendo fica.
            ->afterStateUpdated(function (Set $set, Get $get, $state, string $operation) {
                if ($operation === 'create') {
                    $set('armador_id', null);
                    $set('ctt_agente', null);

                    return;
                }

                $allowed = Pessoa::find($state)?->allowedCarrierIds() ?? collect();

                if ($allowed->isNotEmpty() && ! $allowed->contains((int) $get('armador_id'))) {
                    $set('armador_id', null);
                }
            })
            ->helperText(fn ($state) => self::lines($state ? app(QuotationWarnings::class)->client((int) $state) : []));
    }

    private static function seller(): Select
    {
        return Select::make('vendedor_id')
            ->label('Vendedor')
            ->required()
            ->searchable()
            ->live()
            // A cotação antiga pode ter um vendedor que já saiu da lista; ele continua nela.
            ->options(fn (?CotacaoImpo $record) => DB::table('vendedor')
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $active) => $active->whereNull('deleted_at')->whereNotIn('vendedor_id', EmbarqueForm::HIDDEN_SELLERS))
                    ->orWhere('vendedor_id', $record?->vendedor_id))
                ->orderBy('nome')
                ->pluck('nome', 'vendedor_id'))
            ->helperText(fn ($state, Get $get) => self::lines([$get('pessoa_id') ? app(QuotationWarnings::class)->seller((int) $get('pessoa_id'), $state ? (int) $state : null) : null]));
    }

    /** pessoa/armadoresOptions: com armadores vinculados ao cliente, só eles. */
    private static function carrier(): Select
    {
        return Select::make('armador_id')
            ->label('Armador')
            ->required()
            ->searchable()
            ->live()
            ->disabled(fn (Get $get) => ! $get('pessoa_id'))
            ->options(function (Get $get, ?CotacaoImpo $record) {
                $allowed = Pessoa::find($get('pessoa_id'))?->allowedCarrierIds() ?? collect();

                // Como no legado, o armador gravado continua valendo enquanto o cliente for o mesmo.
                if ($allowed->isNotEmpty() && $record && (int) $record->pessoa_id === (int) $get('pessoa_id')) {
                    $allowed->push((int) $record->armador_id);
                }

                return Armador::query()
                    ->whereNotNull('nome')
                    ->when($allowed->isNotEmpty(), fn ($q) => $q->whereKey($allowed->all()))
                    ->orderBy('nome')
                    ->pluck('nome', 'armador_id');
            })
            ->helperText(fn ($state) => self::lines([$state ? app(QuotationWarnings::class)->carrier((int) $state) : null]));
    }

    /** agente/ajax: empresas do tipo agente com algum país sem restrição. */
    private static function agent(): Select
    {
        return Select::make('agente_id')
            ->label('Agente')
            ->searchable()
            ->live()
            ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                ->where('nome', 'like', "%{$search}%")
                ->whereExists(fn (Builder $q) => $q->from('pessoa_tipo_pessoa as t')->whereColumn('t.pessoa_id', 'pessoa.pessoa_id')->where('t.tipo_pessoa_id', 1))
                ->whereExists(fn (Builder $q) => $q->from('agente_pais as a')->whereColumn('a.agente_id', 'pessoa.pessoa_id')->where('a.restricao', 0))
                ->orderBy('nome')
                ->limit(30)
                ->pluck('nome', 'pessoa_id'))
            ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'))
            ->helperText(fn ($state) => self::lines($state ? app(QuotationWarnings::class)->agent((int) $state) : []));
    }

    /** porto/ajaxPorto: portos e portos secos, pelo começo do nome ou pelo UN/LOCODE. */
    private static function port(string $name, string $label): Select
    {
        return Select::make($name)
            ->label($label)
            ->required()
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => Porto::query()
                ->whereIn('tipo', ['p', 's'])
                ->where(fn ($q) => $q->where('nome', 'like', "{$search}%")->orWhere('uncode', $search))
                ->orderBy('nome')
                ->limit(30)
                ->get()
                ->mapWithKeys(fn (Porto $port) => [$port->getKey() => "{$port->nome} ({$port->uncode})"]))
            ->getOptionLabelUsing(fn ($value) => Porto::find($value)?->label);
    }

    private static function integer(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->integer()
            ->minValue(0)
            ->maxValue(9999);
    }

    private static function measure(string $name, string $label): TextInput
    {
        return DecimalInput::make($name)
            ->label($label)
            ->minValue(0)
            ->maxValue(999999);
    }

    private static function requiresAgentContact(mixed $clientId): bool
    {
        return $clientId && (int) Pessoa::query()->whereKey($clientId)->value('ctt_agente') === 1;
    }

    /** @param  list<?string>  $warnings */
    public static function lines(array $warnings): ?HtmlString
    {
        $warnings = array_filter($warnings);

        return $warnings
            ? new HtmlString('<span class="text-danger-600 dark:text-danger-400">'.implode('<br>', array_map(fn (string $warning) => nl2br(e($warning)), $warnings)).'</span>')
            : null;
    }
}
