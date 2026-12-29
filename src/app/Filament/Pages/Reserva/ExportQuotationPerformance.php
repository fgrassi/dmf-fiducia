<?php

namespace App\Filament\Pages\Reserva;

use App\Actions\CotacaoExpo\PerformanceReport;
use App\Filament\Livewire\ExportPerformanceChart;
use App\Filament\Livewire\ReportSectionTable;
use App\Filament\Resources\CotacoesExpo\Tables\CotacoesExpoTable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * cotacaoExpo/performance (legado), "Performance Exportação": as cotações e os embarques confirmados de cada responsável
 * pelo fechamento no período, com a contagem por status e a participação de cada um no total. Abre pelo botão da lista de
 * cotações de exportação; os medidores do legado viram um gráfico de barras com os mesmos percentuais.
 */
class ExportQuotationPerformance extends Page
{
    protected static ?string $title = 'Performance Exportação';

    protected static ?string $slug = 'cotacoes/performance-exportacao';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** executePerformance (legado): manager, director ou admin; os demais voltam para a lista. */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasLegacyCredential(['manager', 'director', 'admin']);
    }

    public function mount(): void
    {
        $this->form->fill(['de' => now()->startOfMonth()->toDateString(), 'ate' => now()->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(['default' => 1, 'md' => 3])
            ->components([
                DatePicker::make('de')
                    ->label('Período de cadastro: de')
                    ->live(),
                DatePicker::make('ate')
                    ->label('até')
                    ->live(),
                Select::make('responsavel')
                    ->label('Responsável')
                    ->options(fn () => CotacoesExpoTable::authors())
                    ->placeholder('Todos')
                    ->live(),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                EmbeddedSchema::make('form'),
                Group::make(fn () => $this->sections()),
            ]);
    }

    /**
     * Os filtros como o legado os lê: sem data vale o mês corrente até hoje.
     *
     * @return array{de: string, ate: string, responsavel: ?int}
     */
    private function filters(): array
    {
        return [
            'de' => $this->data['de'] ?: now()->startOfMonth()->toDateString(),
            'ate' => $this->data['ate'] ?: now()->toDateString(),
            'responsavel' => filled($this->data['responsavel'] ?? null) ? (int) $this->data['responsavel'] : null,
        ];
    }

    /** @param  array{de: string, ate: string, responsavel: ?int}  $filters */
    public static function run(array $filters): array
    {
        return app(PerformanceReport::class)($filters['de'], $filters['ate'], $filters['responsavel']);
    }

    /** @return list<Grid> */
    private function sections(): array
    {
        $filters = $this->filters();
        $report = self::run($filters);
        $key = md5(json_encode($filters));
        $table = fn (string $section) => Livewire::make(ReportSectionTable::class, ['page' => static::class, 'section' => $section, 'filters' => $filters])
            ->key($section.$key);
        $chart = fn (string $kind) => Livewire::make(ExportPerformanceChart::class, ['kind' => $kind, 'filters' => $filters])
            ->key($kind.$key);
        $quotations = array_sum($report['statuses']);

        return [
            Grid::make(['default' => 1, 'lg' => 2])
                ->schema([
                    Section::make('Embarques confirmados (saída efetiva no período)')
                        ->schema([$report['shipped'] ? $table('shipped') : Text::make('Nenhum embarque confirmado encontrado para o período selecionado.')]),
                    Section::make('Cotações')
                        ->schema([$quotations > 0 ? $table('quotations') : Text::make('Nenhuma cotação encontrada para o período selecionado.')]),
                ]),
            Grid::make(['default' => 1, 'lg' => 2])
                ->visible($quotations > 0 || $report['shipped'])
                ->schema([
                    ...($quotations > 0 ? [$chart(ExportPerformanceChart::STATUS)] : []),
                    $chart(ExportPerformanceChart::SHARES),
                ]),
        ];
    }

    /**
     * Cada responsável e, por último, o total de todos os autores, em negrito, como a linha preta do legado.
     *
     * @param  array{de: string, ate: string, responsavel: ?int}  $filters
     */
    public static function sectionTable(Table $table, string $section, array $filters): Table
    {
        $report = self::run($filters);
        [$rows, $totals, $columns] = $section === 'shipped'
            ? [$report['shipped'], $report['shipped_totals'], ['embarques' => 'Embarques', 'embarques_pct' => '% Embarques', 'equipamentos' => 'Equipamentos', 'equipamentos_pct' => '% Equipamentos']]
            : [$report['quotations'], $report['quotation_totals'], ['cotacoes' => 'Cotações', 'fechamentos' => 'Fechamentos', 'fechamentos_pct' => '% Fechamentos', 'equipamentos' => 'Equipamentos', 'equipamentos_pct' => '% Equipamentos']];
        $records = collect($rows)->keyBy(fn (array $row) => "a{$row['id']}")->all() + ['total' => [
            'id' => null,
            'nome' => 'Total',
            ...$totals,
            ...array_fill_keys(array_filter(array_keys($columns), fn (string $name) => str_ends_with($name, '_pct')), 100),
        ]];
        $bold = fn (array $record) => $record['id'] === null ? FontWeight::Bold : null;

        return $table
            ->records(fn () => $records)
            ->columns([
                TextColumn::make('nome')
                    ->label('Responsável')
                    ->weight($bold),
                ...array_map(fn (string $name, string $label) => TextColumn::make($name)
                    ->label($label)
                    ->alignEnd()
                    ->weight($bold)
                    ->suffix(str_ends_with($name, '_pct') ? '%' : null), array_keys($columns), $columns),
            ]);
    }
}
