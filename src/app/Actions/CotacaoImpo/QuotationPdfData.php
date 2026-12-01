<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Cobranca\Items\ChargeIof;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoContainer;
use App\Models\CotacaoImpoItem;
use App\Services\LegacyMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Os valores da proposta em PDF, como geraPdfCotacaoImpo e CotacaoImpo calculavam (legado: getDespesas*, getTaxasOrigem,
 * getTaxasDestino, getAllIn, getAllInCombustivel, getValorTotal e getValorIof). Os critérios são os do legado, inclusive:
 *
 * - com peso ou volume a cotação é fracionada (LCL) e o PDF só mostra o equipamento LCL;
 * - nas taxas de origem vale a primeira despesa gravada do equipamento, nas de destino a última;
 * - despesa W/M abaixo do mínimo mostra o mínimo no total (na origem, também no valor unitário);
 * - no total do Ocean Freight fracionado só as despesas W/M entram no "Valor Total";
 * - despesa por BL entra no somatório uma vez só, a do último equipamento;
 * - o IOF estimado não multiplica a despesa W/M pelo fator.
 *
 * Diferenças, por correção: equipamento sem frete ou combustível não cria linha de somatório sem moeda, e com mais de uma
 * despesa de frete (ou de combustível) cada equipamento é somado uma vez só (o legado somava uma vez por despesa).
 *
 * @phpstan-type Cell array{symbol: ?string, sale: string, total: string, sum: ?float, minimum: ?string, minimum_sum: ?float, note: string}
 */
class QuotationPdfData
{
    /** tipo_container "LCL". */
    public const LCL_EQUIPMENT = 20;

    /** Over Weight Surcharge: sai em bloco próprio. */
    private const OWS_EXPENSES = [26, 106, 511, 624];

    private const FREIGHT_RULE = 'Ocean Freight';

    private const FUEL_RULE = 'COMBUSTIVEL';

    private const BRL = 1;

    private const PER_BL = 1;

    private const PER_CONTAINER = 2;

    private const WEIGHT_MEASURE = 3;

    private const IOF_RATE = 0.035;

    private const IOF_EXEMPT_RULE = 10;

    private CotacaoImpo $quotation;

    /** @var Collection<int, CotacaoImpoItem> */
    private Collection $items;

    /** @var Collection<int, array{type: int, name: ?string, quantity: int}> */
    private Collection $containers;

    private ?float $factor;

    /** @var array<string, float> */
    private array $subtotals = [];

    /** @var array<string, float> */
    private array $totals = [];

    /**
     * @return array{lcl: bool, containers: list<array{type: int, name: ?string, quantity: int}>, origin: list<array{label: string, cells: array<int, Cell>}>,
     *     freight: array{names: list<string>, values: array<int, array<string, mixed>>}, fuel: array{names: list<string>, values: array<int, array<string, mixed>>},
     *     destination: list<array{label: string, cells: array<int, Cell>}>, ows: list<array<string, mixed>>, all_in: string,
     *     subtotals: array<string, float>, iof: array<string, float>, totals: array<string, float>}
     */
    public function __invoke(CotacaoImpo $quotation): array
    {
        $this->quotation = $quotation;
        $this->items = $quotation->items()->with(['expense.unity', 'saleCurrency', 'equipment'])->orderBy('cotacao_impo_item_id')->get();
        $this->containers = $this->containers();
        $factor = max((float) $quotation->peso, (float) $quotation->volume);
        $this->factor = $factor > 0 ? $factor : null;
        $this->subtotals = [];
        $this->totals = [];

        $freightExpenses = $this->ruleExpenses(self::FREIGHT_RULE);
        $fuelExpenses = $this->ruleExpenses(self::FUEL_RULE);

        // A ordem das chamadas é a das seções do PDF: é nela que as moedas entram nos somatórios.
        $origin = $this->lines(true, [...$freightExpenses, ...$fuelExpenses]);
        $freight = $this->freight($freightExpenses);
        $fuel = $this->fuel($fuelExpenses);
        $destination = $this->lines(false, [...$freightExpenses, ...$fuelExpenses]);
        $ows = $this->ows();
        $iof = $quotation->mostra_somatorio_iof === 's' ? $this->iof() : [];

        $totals = [];

        if ($quotation->mostra_somatorio === 's') {
            foreach ($this->totals as $symbol => $value) {
                $totals[$symbol] = $value + ($iof[$symbol] ?? 0);
            }
        }

        return [
            'lcl' => $this->factor !== null,
            'containers' => $this->containers->all(),
            'origin' => $origin,
            'freight' => $freight,
            'fuel' => $fuel,
            'destination' => $destination,
            'ows' => $ows,
            'all_in' => $this->items->filter(fn (CotacaoImpoItem $item) => $item->all_in)
                ->map(fn (CotacaoImpoItem $item) => (string) $item->expense?->label)
                ->unique()
                ->implode(','),
            'subtotals' => $this->factor !== null && $quotation->mostra_somatorio === 's' ? $this->subtotals : [],
            'iof' => $iof,
            'totals' => $totals,
        ];
    }

    /**
     * Os equipamentos na ordem em que foram incluídos.
     *
     * @return Collection<int, array{type: int, name: ?string, quantity: int}>
     */
    private function containers(): Collection
    {
        $rows = $this->quotation->containers()->with('equipment')->orderBy('cotacao_impo_container_id')->get();

        return ($rows->isEmpty() ? $this->quotation->equipamentos() : $rows->toBase())
            ->map(fn (CotacaoImpoContainer $row) => ['type' => (int) $row->tipo_container_id, 'name' => $row->equipment?->nome, 'quantity' => (int) $row->quantidade])
            ->values();
    }

    /** @return list<int> */
    private function ruleExpenses(string $rule): array
    {
        return DB::table('regra_despesa_cobranca_item as i')
            ->join('regra_despesa_cobranca as r', 'r.regra_despesa_cobranca_id', '=', 'i.regra_despesa_cobranca_id')
            ->where('r.nome', $rule)
            ->pluck('i.despesa_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Taxas de origem ou de destino: uma linha por despesa visível, fora o frete, o combustível e o OWS.
     *
     * @param  list<int>  $excluded
     * @return list<array{label: string, cells: array<int, Cell>}>
     */
    private function lines(bool $origin, array $excluded): array
    {
        $ofSection = $this->items->filter(fn (CotacaoImpoItem $item) => ! $item->oculta && $this->isOrigin($item) === $origin);

        $listed = $ofSection
            ->reject(fn (CotacaoImpoItem $item) => $item->all_in || in_array((int) $item->despesa_id, [...self::OWS_EXPENSES, ...$excluded], true))
            ->pluck('despesa_id')
            ->unique();

        // As células só existem para os tipos usados nas despesas; a despesa sem tipo vale para todos.
        $types = $this->items->pluck('tipo_container_id')->filter()->unique()->map(fn ($type) => (int) $type);
        // Sem nenhum tipo, o legado não monta a seção de origem.
        $names = $origin && $types->isEmpty()
            ? collect()
            : DB::table('fin_expenses')->whereIn('id', $listed)->orderBy('name')->orderBy('id')->pluck('id');
        $lines = [];

        foreach ($names as $expense) {
            $cells = [];

            foreach ($types as $type) {
                $matches = $ofSection->filter(fn (CotacaoImpoItem $item) => (int) $item->despesa_id === (int) $expense
                    && $item->saleCurrency
                    && ($item->tipo_container_id === null || (int) $item->tipo_container_id === $type));
                $item = $origin ? $matches->first() : $matches->last();

                if ($item) {
                    $cells[$type] = $this->cell($item, $origin);
                }
            }

            $first = $ofSection->firstWhere('despesa_id', $expense);
            $this->addLine((int) $first->expense?->ref_unity, $cells, $origin);
            $lines[] = ['label' => (string) $first->expense?->label, 'cells' => $cells];
        }

        return $lines;
    }

    /** O legado compara a coluna com 0 e 1: em branco, a despesa não é de origem nem de destino. */
    private function isOrigin(CotacaoImpoItem $item): ?bool
    {
        $raw = $item->getRawOriginal('origem');

        return $raw === null ? null : (bool) $raw;
    }

    /** @return Cell */
    private function cell(CotacaoImpoItem $item, bool $origin): array
    {
        $value = (float) $item->valor_venda;
        $minimum = (float) $item->venda_minimo;
        $symbol = $item->saleCurrency?->symbol;
        // Sem valor, o legado mostra só o símbolo da moeda.
        $shown = fn (float $amount) => $symbol.' '.($value > 0 ? self::number($amount) : '');
        $counted = fn (float $amount) => $value > 0 ? $amount : null;

        $cell = [
            'symbol' => $symbol, 'sale' => $shown($value), 'total' => $shown($value), 'sum' => $counted($value),
            'minimum' => null, 'minimum_sum' => null, 'note' => $origin ? (string) $item->observacao : '',
        ];

        if ((int) $item->expense?->ref_unity !== self::WEIGHT_MEASURE) {
            return $cell;
        }

        $byFactor = $value * (float) $this->factor;

        if ($byFactor > $minimum) {
            $cell['total'] = $shown($byFactor);
            $cell['sum'] = $counted($byFactor);
        } else {
            $cell['sale'] = $shown($origin ? $minimum : $value);
            $cell['total'] = $shown($minimum);
            $cell['sum'] = $counted($minimum);
        }

        if (! $origin || $minimum > 0) {
            $cell['minimum'] = $shown($minimum);
            $cell['minimum_sum'] = $counted($minimum);
        }

        return $cell;
    }

    /** @param  array<int, Cell>  $cells */
    private function addLine(int $unity, array $cells, bool $origin): void
    {
        if ($this->factor !== null) {
            if ($cell = $cells[self::LCL_EQUIPMENT] ?? null) {
                $this->add($this->subtotals, $cell['symbol'], max((float) $cell['sum'], (float) $cell['minimum_sum']));
            }

            return;
        }

        foreach ($this->containers as $position => $container) {
            $cell = $cells[$container['type']] ?? null;

            // Na origem a célula sem valor não conta; no destino ela ainda abre a linha da moeda.
            if (! $cell || ($origin && $cell['sum'] === null)) {
                continue;
            }

            $this->addToTotals($unity, $cell['symbol'], (float) $cell['sum'], $container['quantity'], $position);
        }
    }

    /** Despesa por BL com mais de um equipamento entra uma vez só, na coluna do último. */
    private function addToTotals(int $unity, ?string $symbol, float $value, int $quantity, int $position): void
    {
        if ($unity === self::PER_BL && $this->containers->count() > 1 && $position !== $this->containers->count() - 1) {
            return;
        }

        $this->add($this->totals, $symbol, $this->totalValue($unity, $value, $quantity));
    }

    /** getValorTotal: por BL, vezes os BLs; por container, vezes a quantidade. Se der zero, fica o valor. */
    private function totalValue(?int $unity, float $value, ?int $quantity): float
    {
        $total = match ($unity) {
            self::PER_BL => (float) $this->quotation->qtd_bl * $value,
            self::PER_CONTAINER => $value * (int) $quantity,
            default => $value,
        };

        return $total ?: $value;
    }

    /** @param  array<string, float>  $sums */
    private function add(array &$sums, ?string $symbol, float $value): void
    {
        if (filled($symbol)) {
            $sums[$symbol] = ($sums[$symbol] ?? 0) + $value;
        }
    }

    /**
     * @param  list<int>  $expenses
     * @return Collection<int, CotacaoImpoItem> as despesas com venda de uma regra
     */
    private function ruleItems(array $expenses): Collection
    {
        return $this->items->filter(fn (CotacaoImpoItem $item) => $item->moeda_venda_id !== null && in_array((int) $item->despesa_id, $expenses, true));
    }

    /**
     * getAllIn e getAllInCombustivel: a soma das despesas da regra num equipamento.
     *
     * @param  Collection<int, CotacaoImpoItem>  $items
     * @return array{empty: bool, symbol: ?string, unity: ?int, unit: string, total: string, sum: float, minimum: ?string, minimum_sum: float, accumulated: string, cost: string}
     */
    private function allIn(Collection $items): array
    {
        $unit = $total = $sum = $minimum = $cost = 0.0;

        foreach ($items as $item) {
            $sale = (float) $item->valor_venda;
            $unit += $sale;

            if ($this->factor !== null && (int) $item->expense?->ref_unity === self::WEIGHT_MEASURE) {
                $charged = max($sale * $this->factor, (float) $item->venda_minimo);
                $total += $charged;
                $sum += $charged;
                $minimum += (float) $item->venda_minimo;
                $cost = $sale;
            } else {
                $sum += $sale;
                $cost += $sale;
            }
        }

        $first = $items->first();
        $symbol = $first?->saleCurrency?->symbol;
        $money = fn (float $value) => $symbol.' '.self::number($value);

        return [
            'empty' => $first === null,
            'symbol' => $symbol,
            'unity' => $first?->expense?->ref_unity === null ? null : (int) $first->expense->ref_unity,
            'unit' => $money($unit),
            'total' => $money($total),
            'sum' => $sum,
            'minimum' => $minimum > 0 ? $money($minimum) : null,
            'minimum_sum' => $minimum,
            'accumulated' => $money($sum),
            'cost' => $money($cost),
        ];
    }

    /**
     * @param  Collection<int, CotacaoImpoItem>  $items
     * @return list<string>
     */
    private function names(Collection $items): array
    {
        return $items->unique('despesa_id')->map(fn (CotacaoImpoItem $item) => (string) $item->expense?->label)->values()->all();
    }

    /**
     * @param  list<int>  $expenses
     * @return array{names: list<string>, values: array<int, array<string, mixed>>} valores por tipo de equipamento
     */
    private function freight(array $expenses): array
    {
        $items = $this->ruleItems($expenses);
        $names = $this->names($items);
        $types = $this->factor !== null ? [self::LCL_EQUIPMENT] : $this->containers->pluck('type')->all();
        $values = [];

        foreach ($types as $position => $type) {
            $values[$type] = $value = $this->allIn($items->where('tipo_container_id', $type));

            if ($value['empty']) {
                continue;
            }

            if ($this->factor !== null) {
                $this->add($this->subtotals, $value['symbol'], max($value['sum'], $value['minimum_sum']));
            } elseif ($names) {
                $this->addToTotals((int) $value['unity'], $value['symbol'], $value['sum'], $this->containers[$position]['quantity'], $position);
            }
        }

        return ['names' => $names, 'values' => $values];
    }

    /**
     * @param  list<int>  $expenses
     * @return array{names: list<string>, values: array<int, array<string, mixed>>}
     */
    private function fuel(array $expenses): array
    {
        $items = $this->ruleItems($expenses);
        $names = $this->names($items);
        $values = [];

        foreach ($this->containers as $container) {
            $values[$container['type']] = $value = $this->allIn($items->where('tipo_container_id', $container['type']));

            if ($value['empty'] || ! $names) {
                continue;
            }

            // No fracionado o legado não passa a quantidade; no cheio, o combustível não tem a regra de uma vez por BL.
            if ($this->factor !== null) {
                $this->add($this->subtotals, $value['symbol'], $this->totalValue($value['unity'], $value['sum'], null));
            } else {
                $this->add($this->totals, $value['symbol'], $this->totalValue($value['unity'], $value['sum'], $container['quantity']));
            }
        }

        return ['names' => $names, 'values' => $values];
    }

    /**
     * Todas as despesas de OWS, quando há alguma visível. No fracionado elas saem junto do frete e entram no somatório.
     *
     * @return list<array{label: string, equipment: ?string, symbol: string, unit: string, total: string, minimum: string, note: string}>
     */
    private function ows(): array
    {
        $items = $this->items->filter(fn (CotacaoImpoItem $item) => in_array((int) $item->despesa_id, self::OWS_EXPENSES, true));

        if (! $items->contains(fn (CotacaoImpoItem $item) => ! $item->all_in && ! $item->oculta)) {
            return [];
        }

        return $items->filter(fn (CotacaoImpoItem $item) => $item->saleCurrency !== null)
            ->map(function (CotacaoImpoItem $item) {
                $symbol = (string) $item->saleCurrency->symbol;
                $money = fn (float $value) => $symbol.' '.self::number($value);
                $total = $this->saleValue($item);

                if ($this->factor !== null) {
                    $this->add($this->subtotals, $symbol, $total);
                }

                return [
                    'label' => (string) $item->expense?->label,
                    'equipment' => $item->equipment?->nome,
                    'symbol' => $symbol,
                    'unit' => $money((float) $item->valor_venda),
                    'total' => $money($total),
                    'minimum' => $money((float) $item->venda_minimo),
                    'note' => (string) $item->observacao,
                ];
            })
            ->values()
            ->all();
    }

    /** CotacaoImpoItem::getVenda: na despesa W/M vale o maior entre venda × fator e o mínimo. */
    private function saleValue(CotacaoImpoItem $item): float
    {
        return (int) $item->expense?->ref_unity === self::WEIGHT_MEASURE
            ? max((float) $item->valor_venda * (float) $this->factor, (float) $item->venda_minimo)
            : (float) $item->valor_venda;
    }

    /**
     * getValorIof: 3,5% das despesas marcadas, com venda em moeda estrangeira e fora das isentas, inclusive as ocultas e as
     * inclusas no frete.
     *
     * @return array<string, float>
     */
    private function iof(): array
    {
        $exempt = [
            ...ChargeIof::BL_FEE_EXPENSES,
            ...DB::table('regra_despesa_cobranca_item')->where('regra_despesa_cobranca_id', self::IOF_EXEMPT_RULE)->pluck('despesa_id')->map(fn ($id) => (int) $id)->all(),
        ];
        $iof = [];

        foreach ($this->items as $item) {
            if (! $item->iof || (float) $item->valor_venda <= 0 || $item->moeda_venda_id === null || (int) $item->moeda_venda_id === self::BRL
                || in_array((int) $item->despesa_id, $exempt, true)) {
                continue;
            }

            $quantity = $this->containers->when($item->tipo_container_id !== null, fn (Collection $rows) => $rows->where('type', (int) $item->tipo_container_id))->sum('quantity');
            $this->add($iof, $item->saleCurrency?->symbol, $this->totalValue((int) $item->expense?->ref_unity, (float) $item->valor_venda, $quantity) * self::IOF_RATE);
        }

        return $iof;
    }

    /** number_format do legado: o PHP 8.4 arredonda meio centavo de outro jeito. */
    public static function number(float $value): string
    {
        return number_format(LegacyMath::round($value, 2), 2, ',', '.');
    }
}
