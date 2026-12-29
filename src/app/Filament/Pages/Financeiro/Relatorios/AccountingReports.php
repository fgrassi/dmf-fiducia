<?php

namespace App\Filament\Pages\Financeiro\Relatorios;

use App\Actions\Contabilidade\AccountingIntegrationFile;
use App\Actions\Contabilidade\ClientFilter;
use App\Actions\Contabilidade\CostsToAccrueReport;
use App\Actions\Contabilidade\ExportAccountingReport;
use App\Actions\Contabilidade\IssuedInvoiceCostsReport;
use App\Actions\Contabilidade\ReceivableClientsReport;
use App\Actions\Contabilidade\ReportPeriod;
use App\Filament\Resources\Charges\ChargeResource;
use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Filament\Resources\OtherPaymentOrders\OtherPaymentOrderResource;
use App\Filament\Resources\PaymentOrders\PaymentOrderResource;
use App\Filament\Support\ReportFields;
use App\Filament\Support\ReportRecords;
use BackedEnum;
use Carbon\Carbon;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * contabilidade/index (legado), "Relatórios Contabilidade": Clientes a Receber, Pagos e não recebidos, Custos das Notas Emitidas no
 * mês e o Arquivo de integração (lançamentos da Propar, com as pendências para ajuste), sempre num período (as duas datas são
 * obrigatórias), com Excel. Fica no menu Relatórios.
 */
class AccountingReports extends Page implements HasTable
{
    use InteractsWithTable;

    /** Relatório => [nome, Action, título do Excel, colunas (chave => [título, tipo])]. */
    private const REPORTS = [
        'receber' => [
            'Clientes a Receber', ReceivableClientsReport::class, 'Clientes a Receber', [
                'cliente' => ['Cliente', 'text'],
                'reserva_data' => ['Reserva Data', 'date'],
                'reserva_numero' => ['Reserva Número', 'text'],
                'nf_data' => ['NF Data', 'date'],
                'nf_numero' => ['NF Número', 'text'],
                'valor' => ['R$ a Receber', 'money'],
            ],
        ],
        'apropriar' => [
            'Pagos e não recebidos', CostsToAccrueReport::class, 'Custos a Apropriar - Pagos e não recebidos', [
                'cliente' => ['Cliente', 'text'],
                'reserva_data' => ['Reserva Data', 'date'],
                'reserva_numero' => ['Reserva Número', 'text'],
                'pago' => ['R$ Pago', 'money'],
                'apropriado' => ['R$ Apropriado', 'money'],
                'saldo' => ['(=) Saldo', 'money'],
            ],
        ],
        'notas' => [
            'Notas emitidas no mês', IssuedInvoiceCostsReport::class, 'Custos das Notas Emitidas no mês', [
                'nf_data' => ['Data NF', 'date'],
                'nf_numero' => ['Número NF', 'text'],
                'reserva_numero' => ['Número Reserva', 'text'],
                'cliente' => ['Cliente', 'text'],
                'usd' => ['USD', 'money'],
                'eur' => ['Euro', 'money'],
                'brl' => ['R$', 'money'],
            ],
        ],
        'integracao' => [
            'Arquivo de integração', AccountingIntegrationFile::class, 'Pendências integração', [
                'data' => ['Data', 'date'],
                'tipo' => ['Tipo', 'text'],
                'cliente' => ['Parte', 'text'],
                'reserva' => ['Reserva', 'text'],
                'documento' => ['Documento', 'text'],
                'valor' => ['Valor', 'money'],
                'motivo' => ['Pendência', 'text'],
                'ajuste' => ['Ajuste', 'text'],
            ],
        ],
    ];

    /** Tela que abre o registro de cada pendência do arquivo de integração. */
    private const INTEGRATION_LINKS = [
        'charge' => ChargeResource::class,
        'booking' => EmbarqueResource::class,
        'payment_order' => PaymentOrderResource::class,
        'other_payment_order' => OtherPaymentOrderResource::class,
    ];

    private const OPEN_ONLY_LABEL = 'Somente notas emitidas e não recebidas';

    protected static ?string $title = 'Relatórios Contabilidade';

    protected static ?string $navigationLabel = 'Relatórios Contabilidade';

    protected static ?string $slug = 'financeiro/relatorios/contabilidade';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    protected static ?string $navigationParentItem = 'Relatórios';

    protected static ?int $navigationSort = 23;

    /** Relatório da requisição: a tabela, o total e o Excel leem o mesmo resultado. */
    protected ?array $report = null;

    /** Aviso do período inválido (as duas datas são obrigatórias). */
    protected ?string $error = null;

    /** security.yml do módulo (legado): credencial financial. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential('financial');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedTable::make(),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadFile')
                ->label(fn () => 'Baixar '.($this->report()['file_name'] ?? 'arquivo'))
                ->icon(Heroicon::ArrowDownTray)
                ->visible(fn () => $this->kind() === 'integracao' && ! $this->error() && ($this->report()['line_count'] ?? 0) > 0)
                ->action(fn () => response()->streamDownload(fn () => print ($this->report()['file']), $this->report()['file_name'], ['Content-Type' => 'text/plain; charset=UTF-8'])),
            Action::make('export')
                ->label('Exportar XLS')
                ->color('gray')
                ->action(function () {
                    $report = $this->report();

                    if ($this->error()) {
                        Notification::make()->title($this->error())->warning()->send();

                        return null;
                    }

                    [, , $title, $columns] = self::REPORTS[$this->kind()];

                    return app(ExportAccountingReport::class)($title.' - '.$report['period'].$this->filterLabel(' - '), $columns, $report['rows'], $report['totals']);
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (int $page, int|string $recordsPerPage, ?string $sortColumn, ?string $sortDirection) => ReportRecords::paginate($this->report()['rows'], $page, $recordsPerPage, $sortColumn, $sortDirection))
            ->description(fn () => $this->error() ?? 'Período: '.$this->report()['period'].$this->filterLabel(' | ').' — '.$this->totalsLabel().$this->integrationSummary())
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading(fn () => $this->error() ?? 'Nenhum registro encontrado para o período.')
            ->filtersLayout(FiltersLayout::AboveContent)
            ->deferFilters()
            ->filtersApplyAction(fn (Action $action) => $action->label('Buscar'))
            ->filtersResetAction(fn (Action $action) => $action->label('Limpar'))
            ->filters([
                Filter::make('periodo')
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 3])
                            ->schema([
                                Select::make('relatorio')
                                    ->label('Relatório')
                                    ->options(array_map(fn (array $report) => $report[0], self::REPORTS))
                                    ->default('receber')
                                    ->required()
                                    ->selectablePlaceholder(false),
                                DatePicker::make('data_ini')
                                    ->label('Data Inicial')
                                    ->default(now()->startOfMonth()),
                                DatePicker::make('data_fim')
                                    ->label('Data Final')
                                    ->default(now()->endOfMonth()),
                                Select::make('conteudo')
                                    ->label('Arquivo de integração')
                                    ->options(['' => 'Mês completo', 'abertas' => self::OPEN_ONLY_LABEL])
                                    ->default('')
                                    ->selectablePlaceholder(false),
                                ReportFields::person('pessoa_id', 'Empresa'),
                                Select::make('grupo_empresa_id')
                                    ->label('Grupo de empresas')
                                    ->searchable()
                                    ->options(fn () => DB::table('grupo_empresa')->orderBy('nome')->pluck('nome', 'grupo_empresa_id')->all()),
                            ]),
                    ]),
            ])
            ->columns([...array_map(fn (string $key, string $type) => TextColumn::make($key)
                // A tabela é montada antes de o filtro ser aplicado: rótulo e visibilidade saem do relatório escolhido na hora de desenhar.
                ->label(fn () => self::REPORTS[$this->kind()][3][$key][0] ?? $key)
                ->visible(fn () => isset(self::REPORTS[$this->kind()][3][$key]))
                ->sortable()
                ->wrap($key === 'cliente')
                ->alignment($type === 'money' ? 'end' : null)
                ->formatStateUsing(fn ($state) => match ($type) {
                    'money' => number_format((float) $state, 2, ',', '.'),
                    'date' => filled($state) ? Carbon::parse($state)->format('d/m/Y') : '',
                    default => $state,
                }), array_keys(self::columnTypes()), self::columnTypes()), TextColumn::make('link')
                ->label('')
                ->state('Abrir')
                ->visible(fn () => $this->kind() === 'integracao')
                ->url(fn (array $record) => $record['link'] ? self::INTEGRATION_LINKS[$record['link'][0]]::getUrl('view', ['record' => $record['link'][1]]) : null)
                ->openUrlInNewTab()]);
    }

    /** @return array<string, string> coluna => tipo, de todos os relatórios (o tipo é o mesmo onde a coluna se repete) */
    private static function columnTypes(): array
    {
        return array_merge(...array_map(fn (array $report) => array_map(fn (array $column) => $column[1], $report[3]), array_values(self::REPORTS)));
    }

    private function error(): ?string
    {
        $this->report();

        return $this->error;
    }

    private function kind(): string
    {
        $kind = $this->tableFilters['periodo']['relatorio'] ?? null;

        return isset(self::REPORTS[$kind]) ? $kind : 'receber';
    }

    /** @return array{rows: list<array<string, mixed>>, totals: array<string, float>, period: string} */
    private function report(): array
    {
        if ($this->report !== null) {
            return $this->report;
        }

        $input = $this->tableFilters['periodo'] ?? [];

        try {
            $result = app(self::REPORTS[$this->kind()][1])($input);
            $this->error = null;
        } catch (DomainException $e) {
            $this->error = $e->getMessage();
            $result = ['rows' => [], 'totals' => []];
        }

        return $this->report = $result + ['period' => $this->error ? '' : ReportPeriod::label(...ReportPeriod::parse($input))];
    }

    /** Empresa e grupo escolhidos, com o separador na frente; vazio sem filtro. */
    private function filterLabel(string $separator): string
    {
        $input = $this->tableFilters['periodo'] ?? [];
        $label = ClientFilter::label($input);

        if ($this->kind() === 'integracao' && ($input['conteudo'] ?? '') === 'abertas') {
            $label = $label === '' ? self::OPEN_ONLY_LABEL : $label.'. '.self::OPEN_ONLY_LABEL;
        }

        return $label === '' ? '' : $separator.$label;
    }

    /** Linhas do arquivo e lotes por tipo, depois do total das pendências. */
    private function integrationSummary(): string
    {
        if ($this->kind() !== 'integracao') {
            return '';
        }

        ['line_count' => $lines, 'counts' => $counts] = $this->report();

        return " | {$lines} linhas no arquivo. Emissão: {$counts['emissao']}. Recebimento: {$counts['recebimento']}. Pagamento: {$counts['pagamento']}. Aquisição: {$counts['apropriacao']}.";
    }

    private function totalsLabel(): string
    {
        [, , , $columns] = self::REPORTS[$this->kind()];

        return collect($this->report()['totals'])
            ->map(fn ($total, $key) => $columns[$key][0].': '.number_format($total, 2, ',', '.'))
            ->implode(' | ');
    }
}
