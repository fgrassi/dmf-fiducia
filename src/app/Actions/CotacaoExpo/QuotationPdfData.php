<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Os valores da proposta em PDF, como cotacaoExpo/pdf e CotacaoExpo calculavam (legado: getNomeFrete, getOutrasDespesas,
 * getAllIn*, getAllFrete*, getDespesasAllIn, getTaxasOrigem*, getTaxasDestino* e getFatorLcl). Os critérios são os do legado,
 * inclusive:
 *
 * - é fracionada (LCL) a cotação com o equipamento LCL; o fator é o maior entre peso/1000 e volume;
 * - despesa W/M fracionada abaixo do mínimo mostra o mínimo no total; sem fator, o total é sempre o mínimo;
 * - no frete fracionado a coluna W/M de uma despesa W/M é o valor da última linha, e as demais somam todas as linhas;
 * - nas outras despesas fracionadas cada linha gravada é uma linha do PDF, e a W/M só usa o fator quando há peso ou volume;
 * - as taxas de origem não repetem o frete, as de destino só não repetem o Over Weight Surcharge;
 * - na cotação por equipamento, a outra despesa sem valor do equipamento mostra a primeira linha dela, e a taxa por BL
 *   (sem equipamento) vale em todas as colunas;
 * - as moedas das taxas de origem e destino por equipamento vêm de linhas com moeda de venda cadastrada.
 *
 * Os equipamentos seguem a ordem de inclusão (o legado não ordenava).
 *
 * @phpstan-type Line array{label: string, values: list<string>}
 */
class QuotationPdfData
{
    /** Over Weight Surcharge: fica fora das linhas de frete e taxas. */
    public const OWS_EXPENSES = [26, 106, 511, 624];

    private const FREIGHT_RULE = 'Ocean Freight';

    private const WEIGHT_MEASURE = 3;

    private const ORIGIN = '1';

    private const DESTINATION = '2';

    /** @var Collection<int, CotacaoExpoItem> */
    private Collection $items;

    private ?float $factor;

    /**
     * Na cotação fracionada os valores de cada linha são W/M ou BL, mínimo e total; na outra, um por equipamento.
     *
     * @return array{lcl: bool, factor: ?float, containers: list<array{type: int, name: string}>, freight: list<Line>, others: list<Line>,
     *     all_in: string, all_in_by_container: list<string>, origin: list<Line>, destination: list<Line>}
     */
    public function __invoke(CotacaoExpo $quotation): array
    {
        $this->items = $quotation->items()->with(['expense.unity', 'saleCurrency', 'equipment'])->orderBy('cotacao_expo_item_id')->get();
        $this->factor = self::factor($quotation);
        $lcl = $quotation->isLcl();
        $containers = $this->containers($quotation);

        $freight = $this->freightExpenses();
        $others = $this->otherExpenses($freight);

        return [
            'lcl' => $lcl,
            'factor' => $this->factor,
            'containers' => $containers->all(),
            'freight' => $lcl ? $this->lclFreight($freight) : $this->byContainer($freight, $containers, fallback: false),
            'others' => $lcl ? $this->lclOthers($others) : $this->byContainer($others, $containers, fallback: true),
            'all_in' => $this->allIn($this->items),
            'all_in_by_container' => $containers->map(fn (array $c) => $c['name'].': '.$this->allIn(
                $this->items->filter(fn (CotacaoExpoItem $i) => $i->tipo_container_id === null || (int) $i->tipo_container_id === $c['type'])
            ))->all(),
            'origin' => $lcl ? $this->lclFees(self::ORIGIN, [...self::OWS_EXPENSES, ...$freight]) : $this->fees(self::ORIGIN, $containers),
            'destination' => $lcl ? $this->lclFees(self::DESTINATION, self::OWS_EXPENSES) : $this->fees(self::DESTINATION, $containers),
        ];
    }

    /** getFatorLcl: o maior entre o peso em toneladas e o volume; sem nenhum dos dois, nulo. */
    public static function factor(CotacaoExpo $quotation): ?float
    {
        $weight = (float) $quotation->peso;
        $volume = (float) $quotation->volume;

        return $weight > 0 || $volume > 0 ? max($weight / 1000, $volume) : null;
    }

    public static function number(float $value, int $decimals = 2): string
    {
        return number_format($value, $decimals, ',', '.');
    }

    /**
     * getTipoContainer: os equipamentos gravados ou, sem eles, os das despesas.
     *
     * @return Collection<int, array{type: int, name: string}>
     */
    private function containers(CotacaoExpo $quotation): Collection
    {
        $rows = $quotation->containers()->with('equipment')->orderBy('cotacao_expo_container_id')->get();

        return ($rows->isEmpty() ? $this->items : $rows)
            ->filter(fn ($row) => $row->equipment)
            ->map(fn ($row) => ['type' => (int) $row->tipo_container_id, 'name' => (string) $row->equipment->nome])
            ->unique('type')
            ->values()
            ->toBase();
    }

    /**
     * getNomeFrete: despesas da cotação que estão numa regra "Ocean Freight".
     *
     * @return list<int>
     */
    private function freightExpenses(): array
    {
        $rule = DB::table('regra_despesa_cobranca_item as i')
            ->join('regra_despesa_cobranca as r', 'r.regra_despesa_cobranca_id', '=', 'i.regra_despesa_cobranca_id')
            ->where('r.nome', self::FREIGHT_RULE)
            ->pluck('i.despesa_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $this->expenseIds($this->items->filter(fn (CotacaoExpoItem $i) => in_array((int) $i->despesa_id, $rule, true)));
    }

    /**
     * getOutrasDespesas: as despesas sem local e com all in zero (all in nulo fica de fora), fora o frete e o OWS.
     *
     * @param  list<int>  $freight
     * @return list<int>
     */
    private function otherExpenses(array $freight): array
    {
        $excluded = [...self::OWS_EXPENSES, ...$freight];

        return $this->expenseIds($this->items->filter(fn (CotacaoExpoItem $i) => in_array((string) $i->local, ['', '0'], true)
            && $i->getRawOriginal('all_in') !== null
            && ! $i->all_in
            && ! in_array((int) $i->despesa_id, $excluded, true)));
    }

    /**
     * getAllInLCL, por despesa de frete: todas as linhas dela somadas.
     *
     * @param  list<int>  $expenses
     * @return list<Line>
     */
    private function lclFreight(array $expenses): array
    {
        return array_map(function (int $expense) {
            $items = $this->itemsOf($expense);
            $wm = (int) $items->first()->expense?->ref_unity === self::WEIGHT_MEASURE;
            [$cost, $total, $minimum] = [0.0, 0.0, 0.0];

            foreach ($items as $item) {
                $sale = (float) $item->valor_venda;
                $itemMinimum = (float) $item->venda_minimo;

                if ($wm) {
                    $cost = $sale;
                    $total += $sale * $this->factor > $itemMinimum ? $sale * $this->factor : $itemMinimum;
                    $minimum += $itemMinimum;
                } else {
                    $cost += $sale;
                    $total += $sale;
                }
            }

            return $this->lclLine($items->first(), $cost, $minimum, $total);
        }, $expenses);
    }

    /**
     * getAllFreteLCL: cada linha gravada das outras despesas.
     *
     * @param  list<int>  $expenses
     * @return list<Line>
     */
    private function lclOthers(array $expenses): array
    {
        $lines = [];

        foreach ($expenses as $expense) {
            $items = $this->itemsOf($expense);

            foreach ($items as $item) {
                $wm = $this->factor && (int) $item->expense?->ref_unity === self::WEIGHT_MEASURE;
                [$cost, $minimum, $total] = $wm ? $this->weightMeasure($item) : [(float) $item->valor_venda, 0.0, (float) $item->valor_venda];
                $lines[] = $this->lclLine($items->first(), $cost, $minimum, $total);
            }
        }

        return $lines;
    }

    /**
     * getTaxasOrigemLCL (por nome da despesa) e getTaxasDestinoLCL (na ordem gravada): uma linha por despesa gravada.
     *
     * @param  list<int>  $excluded
     * @return list<Line>
     */
    private function lclFees(string $local, array $excluded): array
    {
        $items = $this->items->filter(fn (CotacaoExpoItem $i) => ! $i->oculta
            && (string) $i->local === $local
            && ! $i->all_in
            && ! in_array((int) $i->despesa_id, $excluded, true));

        if ($local === self::ORIGIN) {
            $items = $items->sortBy(fn (CotacaoExpoItem $i) => (string) $i->expense?->name);
        }

        return $items->map(function (CotacaoExpoItem $item) {
            [$cost, $minimum, $total] = (int) $item->expense?->ref_unity === self::WEIGHT_MEASURE
                ? $this->weightMeasure($item)
                : [(float) $item->valor_venda, 0.0, (float) $item->valor_venda];

            return $this->lclLine($item, $cost, $minimum, $total);
        })->values()->all();
    }

    /** @return array{float, float, float} W/M ou BL, mínimo e total da despesa W/M */
    private function weightMeasure(CotacaoExpoItem $item): array
    {
        $sale = (float) $item->valor_venda;
        $minimum = (float) $item->venda_minimo;

        return [$sale, $minimum, $sale * $this->factor > $minimum ? $sale * $this->factor : $minimum];
    }

    /** @return Line */
    private function lclLine(CotacaoExpoItem $item, float $cost, float $minimum, float $total): array
    {
        return [
            'label' => (string) $item->expense?->label,
            'values' => [$this->money($item, $cost), $minimum > 0 ? $this->money($item, $minimum) : '', $this->money($item, $total)],
        ];
    }

    /**
     * getAllIn (frete) e getAllFrete (outras despesas): a venda da linha do equipamento. Nas outras despesas, sem ela vale a
     * primeira linha da despesa.
     *
     * @param  list<int>  $expenses
     * @param  Collection<int, array{type: int, name: string}>  $containers
     * @return list<Line>
     */
    private function byContainer(array $expenses, Collection $containers, bool $fallback): array
    {
        return array_map(function (int $expense) use ($containers, $fallback) {
            $items = $this->itemsOf($expense);

            return [
                'label' => (string) $items->first()->expense?->label,
                'values' => $containers->map(function (array $c) use ($items, $fallback) {
                    $item = $items->first(fn (CotacaoExpoItem $i) => (int) $i->tipo_container_id === $c['type']) ?? ($fallback ? $items->first() : null);

                    return $item ? $this->money($item, (float) $item->valor_venda) : '';
                })->all(),
            ];
        }, $expenses);
    }

    /**
     * getTaxasOrigem/getDespesas e getTaxasDestino/getDespesasDestino: as despesas por nome; a linha por BL (sem equipamento)
     * vale em todas as colunas, senão a do equipamento. Valor zero mostra só a moeda.
     *
     * @param  Collection<int, array{type: int, name: string}>  $containers
     * @return list<Line>
     */
    private function fees(string $local, Collection $containers): array
    {
        $visible = $this->items->filter(fn (CotacaoExpoItem $i) => ! $i->oculta && (string) $i->local === $local);
        $expenses = $visible->filter(fn (CotacaoExpoItem $i) => ! $i->all_in && ! in_array((int) $i->despesa_id, self::OWS_EXPENSES, true))
            ->sortBy(fn (CotacaoExpoItem $i) => (string) $i->expense?->name);

        return array_map(function (int $expense) use ($visible, $containers) {
            $items = $visible->filter(fn (CotacaoExpoItem $i) => (int) $i->despesa_id === $expense && $i->saleCurrency);
            $perBl = $items->first(fn (CotacaoExpoItem $i) => $i->tipo_container_id === null);

            return [
                'label' => (string) $this->itemsOf($expense)->first()->expense?->label,
                'values' => $containers->map(function (array $c) use ($items, $perBl) {
                    $item = $perBl ?? $items->first(fn (CotacaoExpoItem $i) => (int) $i->tipo_container_id === $c['type']);

                    return $item ? trim($item->saleCurrency->symbol.' '.((float) $item->valor_venda > 0 ? self::number((float) $item->valor_venda) : '')) : '';
                })->all(),
            ];
        }, $this->expenseIds($expenses));
    }

    /**
     * getDespesasAllIn: os nomes das despesas inclusas no frete, sem repetir.
     *
     * @param  Collection<int, CotacaoExpoItem>  $items
     */
    private function allIn(Collection $items): string
    {
        return $items->filter(fn (CotacaoExpoItem $i) => $i->all_in)
            ->map(fn (CotacaoExpoItem $i) => (string) $i->expense?->label)
            ->unique()
            ->implode(', ');
    }

    /** @return Collection<int, CotacaoExpoItem> */
    private function itemsOf(int $expense): Collection
    {
        return $this->items->filter(fn (CotacaoExpoItem $i) => (int) $i->despesa_id === $expense)->values();
    }

    /**
     * @param  Collection<int, CotacaoExpoItem>  $items
     * @return list<int>
     */
    private function expenseIds(Collection $items): array
    {
        return $items->filter(fn (CotacaoExpoItem $i) => $i->expense)->pluck('despesa_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function money(CotacaoExpoItem $item, float $value): string
    {
        return trim($item->saleCurrency?->symbol.' '.self::number($value));
    }
}
