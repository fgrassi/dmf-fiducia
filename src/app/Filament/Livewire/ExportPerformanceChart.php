<?php

namespace App\Filament\Livewire;

use App\Actions\CotacaoExpo\PerformanceReport;
use App\Filament\Pages\Reserva\ExportQuotationPerformance;
use App\Models\CotacaoExpo;
use Filament\Widgets\ChartWidget;
use Livewire\Attributes\Locked;

/**
 * Os gráficos da "Performance Exportação": as cotações por status (a rosca do legado) e a participação de cada responsável
 * no total de fechamentos, equipamentos fechados e equipamentos embarcados (os medidores do legado, que só mostravam quem
 * tinha algum número).
 */
class ExportPerformanceChart extends ChartWidget
{
    public const STATUS = 'status';

    public const SHARES = 'shares';

    protected ?string $maxHeight = '320px';

    #[Locked]
    public string $kind = self::STATUS;

    /** @var array{de: string, ate: string, responsavel: ?int} */
    #[Locked]
    public array $filters = [];

    /** @param  array{de: string, ate: string, responsavel: ?int}  $filters */
    public function mount(string $kind = self::STATUS, array $filters = []): void
    {
        $this->kind = $kind;
        $this->filters = $filters;

        parent::mount();
    }

    public function getHeading(): string
    {
        return $this->kind === self::STATUS ? 'Cotações por Status' : 'Participação no total (%)';
    }

    protected function getType(): string
    {
        return $this->kind === self::STATUS ? 'doughnut' : 'bar';
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return $this->kind === self::STATUS
            ? ['scales' => ['x' => ['display' => false], 'y' => ['display' => false]]]
            : ['scales' => ['y' => ['min' => 0, 'max' => 100]]];
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $report = ExportQuotationPerformance::run($this->filters);

        if ($this->kind === self::STATUS) {
            $statuses = array_filter($report['statuses'], fn (int $count, int $status) => $count > 0 && isset(CotacaoExpo::STATUSES[$status]), ARRAY_FILTER_USE_BOTH);

            return [
                'labels' => array_values(array_intersect_key(CotacaoExpo::STATUSES, $statuses)),
                'datasets' => [[
                    'data' => array_values($statuses),
                    'backgroundColor' => array_values(array_intersect_key(PerformanceReport::STATUS_COLORS, $statuses)),
                ]],
            ];
        }

        $authors = collect([...$report['quotations'], ...$report['shipped']])->pluck('nome', 'id');
        $share = fn (array $rows, string $field) => $authors->keys()
            ->map(fn (int $id) => collect($rows)->firstWhere('id', $id)[$field] ?? 0)
            ->all();

        return [
            'labels' => $authors->values()->all(),
            'datasets' => [
                ['label' => 'Fechamentos', 'data' => $share($report['quotations'], 'fechamentos_pct'), 'backgroundColor' => '#029ae4'],
                ['label' => 'Equipamentos fechados', 'data' => $share($report['quotations'], 'equipamentos_pct'), 'backgroundColor' => '#a9d70b'],
                ['label' => 'Equipamentos embarcados', 'data' => $share($report['shipped'], 'equipamentos_pct'), 'backgroundColor' => '#f9c802'],
            ],
        ];
    }
}
