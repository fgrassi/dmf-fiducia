<?php

namespace App\Filament\Resources\CotacoesExpo\Schemas;

use App\Actions\Booking\Creation\RegisterFinalDestination;
use App\Actions\CotacaoExpo\QuotationAttributes;
use App\Actions\CotacaoExpo\QuotationWarnings;
use App\Filament\Resources\Embarques\Schemas\EmbarqueForm;
use App\Filament\Support\DecimalInput;
use App\Models\Armador;
use App\Models\CotacaoExpo;
use App\Models\Pessoa;
use App\Models\Porto;
use App\Models\Produto;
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

/** cotacaoExpo/index e show (legado): o formulário de criação e de edição, com as listas e os avisos da tela do legado. */
class CotacaoExpoForm
{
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
                        self::carrier(),
                        self::product(),
                        Toggle::make('mostra_armador')
                            ->label('Mostrar o armador no PDF'),
                    ]),
                Section::make('Rota e condições')
                    ->columns(3)
                    ->schema([
                        Textarea::make('place_of_receipt')
                            ->label('Place of Receipt')
                            ->rows(2)
                            ->maxLength(255),
                        self::port('porto_origem_id', 'Porto Origem'),
                        TextInput::make('transbordo')
                            ->label('Transbordo')
                            ->helperText('Se não houver, informe "DIRETO".')
                            ->required()
                            ->maxLength(255),
                        self::port('porto_destino_id', 'Porto Destino')
                            ->live()
                            ->helperText(fn ($state) => self::lines([$state ? app(QuotationWarnings::class)->specialInstruction((int) $state) : null])),
                        self::finalDestination(),
                        TextInput::make('transit_time')
                            ->label('Transit Time')
                            ->required()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(9999),
                        TextInput::make('frequencia')
                            ->label('Frequência')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('free_time_destino')
                            ->label('Free Time (destino)')
                            ->integer()
                            ->minValue(0)
                            ->maxValue(9999),
                        DatePicker::make('effective_date')
                            ->label('Data Efetiva'),
                        DatePicker::make('validade')
                            ->label('Validade')
                            ->required(),
                    ]),
                Section::make('Carga')
                    ->columns(3)
                    ->schema([
                        Select::make('equipamentos')
                            ->label('Tipo de Container')
                            ->visibleOn('create')
                            ->multiple()
                            ->required()
                            ->rule(fn () => function (string $attribute, $value, $fail) {
                                if (count($value) > 1 && in_array(QuotationAttributes::LCL_EQUIPMENT, array_map('intval', $value), true)) {
                                    $fail('Não é possível adicionar equipamentos LCL e FCL na mesma cotação');
                                }
                            })
                            ->options(fn () => TipoContainer::query()->where('tipo_embarque', 'm')->orderBy('nome')->pluck('nome', 'tipo_container_id')),
                        self::measure('peso', 'Peso'),
                        self::measure('volume', 'Volume'),
                        Textarea::make('observacao')
                            ->label('Observação')
                            ->default(QuotationAttributes::DEFAULT_REMARKS)
                            ->rows(8)
                            ->maxLength(65000)
                            ->columnSpanFull(),
                    ]),
                Section::make('Equipamentos')
                    ->visibleOn('edit')
                    ->description('Equipamento novo importa as taxas de origem do armador. Remover um equipamento apaga as despesas dele. A carga fracionada (LCL) não se mistura com outro equipamento.')
                    ->schema([
                        self::equipmentRows(),
                    ]),
            ]);
    }

    private static function equipmentRows(): Repeater
    {
        return Repeater::make('equipamentos_linhas')
            ->hiddenLabel()
            ->columns(2)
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
                    ->options(fn (?CotacaoExpo $record) => TipoContainer::query()
                        ->where('tipo_embarque', 'm')
                        ->orWhereIn('tipo_container_id', $record?->equipamentos()->pluck('tipo_container_id')->all() ?? [])
                        ->orderBy('nome')
                        ->pluck('nome', 'tipo_container_id')),
                TextInput::make('quantidade')
                    ->label('Quantidade')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(9999)
                    ->default(1),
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
            // O endereço de destino final é do cliente.
            ->afterStateUpdated(fn (Set $set) => $set('destino_final_id', null))
            ->getSearchResultsUsing(fn (string $search) => Pessoa::query()
                ->where('nome', 'like', "%{$search}%")
                ->orderByRaw('case when nome like ? then 0 else 1 end', ["{$search}%"])
                ->orderBy('nome')
                ->limit(30)
                ->pluck('nome', 'pessoa_id'))
            ->getOptionLabelUsing(fn ($value) => Pessoa::query()->whereKey($value)->value('nome'))
            ->helperText(fn ($state) => self::lines($state ? app(QuotationWarnings::class)->client((int) $state) : []));
    }

    private static function seller(): Select
    {
        return Select::make('vendedor_id')
            ->label('Vendedor')
            ->required()
            ->searchable()
            ->options(fn () => DB::table('vendedor')
                ->whereNull('deleted_at')
                ->whereNotIn('vendedor_id', EmbarqueForm::HIDDEN_SELLERS)
                ->orderBy('nome')
                ->pluck('nome', 'vendedor_id'));
    }

    /** Com a MSC o texto sobre o transit time entra nas observações; com outro armador ele sai (verificaObservacaoArmador). */
    private static function carrier(): Select
    {
        return Select::make('armador_id')
            ->label('Armador')
            ->required()
            ->searchable()
            ->live()
            ->afterStateUpdated(fn (Set $set, Get $get, $state) => $set('observacao', QuotationAttributes::remarksFor((string) $get('observacao'), (int) $state)))
            ->options(fn () => Armador::query()->whereNotNull('nome')->orderBy('nome')->pluck('nome', 'armador_id'));
    }

    /** produtos/ajax; o "+" cadastra um produto novo (criarProduto). */
    private static function product(): Select
    {
        return Select::make('produto_id')
            ->label('Produto')
            ->required()
            ->searchable()
            ->options(fn () => Produto::query()->orderBy('nome')->pluck('nome', 'id'))
            ->createOptionModalHeading('Cadastrando um novo produto')
            ->createOptionForm([
                TextInput::make('nome')
                    ->label('Novo Produto')
                    ->required()
                    ->maxLength(255),
            ])
            ->createOptionUsing(fn (array $data) => Produto::create($data)->getKey());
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

    /** O destino final é um endereço do cliente; o "+" cadastra um novo, depois de escolhido o cliente (gravarFinalDestination). */
    private static function finalDestination(): Select
    {
        return Select::make('destino_final_id')
            ->label('Final Destination')
            ->options(fn (Get $get) => app(RegisterFinalDestination::class)->options($get('pessoa_id')))
            ->helperText('Escolha o cliente para ver e cadastrar os endereços dele.')
            ->createOptionModalHeading('Novo destino final')
            ->createOptionForm([
                Select::make('pais_id')
                    ->label('País')
                    ->required()
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (Set $set) {
                        $set('estado_id', null);
                        $set('cidade_id', null);
                    })
                    ->options(fn () => DB::table('paises')->orderBy('nome')->pluck('nome', 'paises_id')),
                Select::make('estado_id')
                    ->label('Estado')
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('cidade_id', null))
                    ->options(fn (Get $get) => DB::table('estados')->where('paises_id', $get('pais_id'))->orderBy('nome')->pluck('nome', 'estados_id')),
                Select::make('cidade_id')
                    ->label('Cidade')
                    ->required()
                    ->searchable()
                    ->options(fn (Get $get) => DB::table('cidades')
                        ->when(
                            $get('estado_id'),
                            fn (Builder $q, $id) => $q->where('estados_id', $id),
                            fn (Builder $q) => $q->whereIn('estados_id', DB::table('estados')->where('paises_id', $get('pais_id'))->select('estados_id')),
                        )
                        ->orderBy('nome')
                        ->pluck('nome', 'cidades_id')),
                Textarea::make('endereco')
                    ->label('Endereço'),
                TextInput::make('zip_code')
                    ->label('Zip Code'),
            ])
            ->createOptionUsing(fn (array $data, Get $get) => app(RegisterFinalDestination::class)($data, (int) $get('pessoa_id')))
            ->createOptionAction(fn (Action $action) => $action->visible(fn (Get $get) => filled($get('pessoa_id'))));
    }

    private static function measure(string $name, string $label): TextInput
    {
        return DecimalInput::make($name)
            ->label($label)
            ->minValue(0)
            ->maxValue(999999);
    }

    /** @param  list<?string>  $warnings */
    private static function lines(array $warnings): ?HtmlString
    {
        $warnings = array_filter($warnings);

        return $warnings
            ? new HtmlString('<span class="text-danger-600 dark:text-danger-400">'.implode('<br>', array_map(fn (string $warning) => nl2br(e($warning)), $warnings)).'</span>')
            : null;
    }
}
