<?php

namespace App\Actions\CotacaoExpo;

use App\Filament\Resources\CotacoesExpo\Tables\CotacoesExpoTable;
use App\Models\CotacaoExpo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/performance (legado: CotacaoExpo::getPerformanceMetrics*, getConfirmedEmbarquesMetrics* e
 * buildPerformancePresentation). No período de cadastro, as cotações de cada responsável pelo fechamento, as fechadas
 * (associadas a reserva) e os equipamentos das reservas delas; com a saída efetiva no período, as reservas confirmadas
 * (com confirmação de saída) e os equipamentos delas. Os percentuais são sobre o total de todos os autores, inclusive os
 * que não estão na lista de responsáveis, como no legado.
 *
 * Diferença, por correção: a reserva com mais de uma confirmação de saída soma os equipamentos uma vez só (o legado os
 * somava uma vez por confirmação).
 *
 * @phpstan-type QuotationRow array{id: int, nome: string, cotacoes: int, fechamentos: int, fechamentos_pct: int, equipamentos: int, equipamentos_pct: int}
 * @phpstan-type ShippedRow array{id: int, nome: string, embarques: int, embarques_pct: int, equipamentos: int, equipamentos_pct: int}
 */
class PerformanceReport
{
    /** getStatusChartColors (legado). */
    public const STATUS_COLORS = [CotacaoExpo::CREATED => '#f9c802', CotacaoExpo::ASSOCIATED => '#a9d70b', CotacaoExpo::FINISHED => '#ff0000'];

    /**
     * Com um responsável, as linhas são só as dele e a contagem por status é a dele; sem, as de cada responsável com algum
     * número. Um responsável fora da lista vale como "todos".
     *
     * @return array{author: ?int, statuses: array<int, int>, quotations: list<QuotationRow>, quotation_totals: array{cotacoes: int, fechamentos: int, equipamentos: int},
     *     shipped: list<ShippedRow>, shipped_totals: array{embarques: int, equipamentos: int}}
     */
    public function __invoke(string $from, string $to, ?int $author = null): array
    {
        $authors = CotacoesExpoTable::authors();
        $author = $author && isset($authors[$author]) ? $author : null;
        $names = $author ? [$author => $authors[$author]] : $authors;

        $quotations = $this->quotations("{$from} 00:00:00", "{$to} 23:59:59");
        $shipped = $this->shipped($from, $to);

        $quotationTotals = [
            'cotacoes' => (int) $quotations->sum('cotacoes'),
            'fechamentos' => (int) $quotations->sum('fechamentos'),
            'equipamentos' => (int) $quotations->sum('equipamentos'),
        ];
        $shippedTotals = ['embarques' => (int) $shipped->sum('embarques'), 'equipamentos' => (int) $shipped->sum('equipamentos')];

        $statuses = [CotacaoExpo::CREATED => 0, CotacaoExpo::ASSOCIATED => 0, CotacaoExpo::FINISHED => 0];

        foreach ($author ? $quotations->only([$author]) : $quotations as $row) {
            foreach ($row['statuses'] as $status => $count) {
                $statuses[$status] = ($statuses[$status] ?? 0) + $count;
            }
        }

        return [
            'author' => $author,
            'statuses' => $statuses,
            'quotations' => collect($names)
                ->map(fn (string $name, int $id) => [
                    'id' => $id,
                    'nome' => $name,
                    'cotacoes' => $cotacoes = (int) ($quotations[$id]['cotacoes'] ?? 0),
                    'fechamentos' => $closed = (int) ($quotations[$id]['fechamentos'] ?? 0),
                    'fechamentos_pct' => self::share($closed, $quotationTotals['fechamentos']),
                    'equipamentos' => $equipment = (int) ($quotations[$id]['equipamentos'] ?? 0),
                    'equipamentos_pct' => self::share($equipment, $quotationTotals['equipamentos']),
                ])
                ->filter(fn (array $row) => $row['cotacoes'] || $row['fechamentos'] || $row['equipamentos'])
                ->values()
                ->all(),
            'quotation_totals' => $quotationTotals,
            'shipped' => collect($names)
                ->map(fn (string $name, int $id) => [
                    'id' => $id,
                    'nome' => $name,
                    'embarques' => $bookings = (int) ($shipped[$id]['embarques'] ?? 0),
                    'embarques_pct' => self::share($bookings, $shippedTotals['embarques']),
                    'equipamentos' => $equipment = (int) ($shipped[$id]['equipamentos'] ?? 0),
                    'equipamentos_pct' => self::share($equipment, $shippedTotals['equipamentos']),
                ])
                ->filter(fn (array $row) => $row['embarques'] || $row['equipamentos'])
                ->values()
                ->all(),
            'shipped_totals' => $shippedTotals,
        ];
    }

    /**
     * Por autor (nulo incluso, que só conta nos totais): as cotações por status, as fechadas e os equipamentos das reservas delas.
     *
     * @return Collection<int|string, array{statuses: array<int, int>, cotacoes: int, fechamentos: int, equipamentos: int}>
     */
    private function quotations(string $from, string $to): Collection
    {
        $inPeriod = fn (Builder $query) => $query->whereBetween('c.created_at', [$from, $to]);

        $counts = $inPeriod(DB::table('cotacao_expo as c'))
            ->selectRaw('c.created_by, COALESCE(c.status, 0) as status, COUNT(*) as qtd')
            ->groupBy('c.created_by', DB::raw('COALESCE(c.status, 0)'))
            ->get();
        $equipment = $inPeriod(DB::table('mercadoria as m'))
            ->join('embarque as e', 'e.embarque_id', '=', 'm.embarque_id')
            ->join('cotacao_expo as c', 'c.cotacao_expo_id', '=', 'e.cotacao_expo_id')
            ->where('c.status', CotacaoExpo::ASSOCIATED)
            ->groupBy('c.created_by')
            ->selectRaw('c.created_by, COALESCE(SUM(m.quantidade), 0) as total')
            ->pluck('total', 'created_by');

        return $counts->groupBy(fn ($row) => (int) $row->created_by)
            ->map(fn (Collection $rows, int $author) => [
                'statuses' => $statuses = $rows->mapWithKeys(fn ($row) => [(int) $row->status => (int) $row->qtd])->all(),
                'cotacoes' => array_sum($statuses),
                'fechamentos' => $statuses[CotacaoExpo::ASSOCIATED] ?? 0,
                'equipamentos' => (int) ($equipment[$author] ?? 0),
            ]);
    }

    /**
     * Por autor: as reservas com saída efetiva no período e confirmação de saída, e os equipamentos delas.
     *
     * @return Collection<int, array{embarques: int, equipamentos: int}>
     */
    private function shipped(string $from, string $to): Collection
    {
        $bookings = fn () => DB::table('embarque as e')
            ->join('cotacao_expo as c', 'c.cotacao_expo_id', '=', 'e.cotacao_expo_id')
            ->whereBetween('e.saida_efetiva', [$from, $to])
            ->whereNotNull('c.created_by')
            ->whereExists(fn (Builder $q) => $q->from('departure_confirmation as dc')->whereColumn('dc.ref_embarque', 'e.embarque_id'))
            ->groupBy('c.created_by');

        $count = $bookings()->selectRaw('c.created_by, COUNT(DISTINCT e.embarque_id) as total')->pluck('total', 'created_by');
        $equipment = $bookings()->join('mercadoria as m', 'm.embarque_id', '=', 'e.embarque_id')
            ->selectRaw('c.created_by, COALESCE(SUM(m.quantidade), 0) as total')
            ->pluck('total', 'created_by');

        return $count->mapWithKeys(fn ($total, $author) => [(int) $author => ['embarques' => (int) $total, 'equipamentos' => (int) ($equipment[$author] ?? 0)]]);
    }

    private static function share(int $value, int $total): int
    {
        return $total > 0 ? (int) round($value / $total * 100) : 0;
    }
}
