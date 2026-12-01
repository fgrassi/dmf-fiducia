<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Os avisos de cada despesa na lista de cotacaoImpo/loadDespesas (legado: verificaVenda, verificaMatrizArmador,
 * verificaMatrizDespachante, verificaMatrizCliente e verificaDiferencaMatrizes de CotacaoImpoItem), com os critérios do legado:
 *
 * - margem baixa: cobrança CC, na mesma moeda, com venda acima do custo em menos de 10% (venda igual ou abaixo do custo não marca);
 * - marcas A, D e C: há linha vigente e sem data final na matriz do armador (de qualquer tipo de operação), do despachante ou do
 *   cliente, para a despesa e o equipamento;
 * - diferença: a venda não bate com o valor da matriz do cliente ou do despachante (que no despachante é o custo), sem olhar a moeda.
 */
class ItemChecks
{
    private const MINIMUM_MARGIN = 1.1;

    private const OPERATIONS = ['i', 'b'];

    /**
     * @return array<int, array{low_margin: bool, carrier: bool, broker: bool, client: bool, difference: ?string}> por id do item
     */
    public function __invoke(CotacaoImpo $quotation): array
    {
        $items = $quotation->items()->with('saleCurrency')->get();

        if ($items->isEmpty()) {
            return [];
        }

        $expenses = $items->pluck('despesa_id')->unique()->all();
        $carrier = $this->carrierRows($quotation, $expenses);
        $broker = $this->brokerRows($quotation, $expenses);
        $client = $this->clientRows($quotation, $expenses);

        return $items->mapWithKeys(function (CotacaoImpoItem $item) use ($carrier, $broker, $client) {
            $ofClient = $this->matching($client, $item);
            $ofBroker = $this->matching($broker, $item);

            return [$item->getKey() => [
                'low_margin' => $this->hasLowMargin($item),
                'carrier' => $this->matching($carrier, $item)->isNotEmpty(),
                'broker' => $ofBroker->isNotEmpty(),
                'client' => $ofClient->isNotEmpty(),
                'difference' => $this->difference($item, ['Matriz Cliente' => $ofClient->first(), 'Matriz Despachante' => $ofBroker->first()]),
            ]];
        })->all();
    }

    private function hasLowMargin(CotacaoImpoItem $item): bool
    {
        $purchase = (float) $item->valor_compra;
        $sale = (float) $item->valor_venda;

        return $item->tipo_cobranca === 'c'
            && (int) $item->moeda_compra_id === (int) $item->moeda_venda_id
            && $purchase > 0
            && $sale > $purchase
            && $sale / $purchase < self::MINIMUM_MARGIN;
    }

    /** @param  array<string, ?object>  $rows  a primeira linha de cada matriz que traz a despesa */
    private function difference(CotacaoImpoItem $item, array $rows): ?string
    {
        // Só a venda em branco fica sem comparar: para o legado, a venda gravada como 0,00 é um valor.
        if ($item->valor_venda === null) {
            return null;
        }

        $sale = round((float) $item->valor_venda, 2);

        $lines = collect($rows)
            ->filter(fn (?object $row) => $row && round((float) $row->expense_value, 2) !== $sale)
            ->map(fn (object $row, string $matrix) => "{$matrix}: ".$this->money($row->symbol, (float) $row->expense_value));

        return $lines->isEmpty()
            ? null
            : 'Valor na Cotação: '.$this->money($item->saleCurrency?->symbol, $sale)."\n\n".$lines->implode("\n");
    }

    private function money(?string $symbol, float $value): string
    {
        return trim($symbol.' '.number_format($value, 2, ',', '.'));
    }

    /**
     * As linhas da despesa que valem para o equipamento do item; sem equipamento, só as linhas sem equipamento.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function matching(Collection $rows, CotacaoImpoItem $item): Collection
    {
        return $rows->filter(fn (object $row) => (int) $row->ref_expense === (int) $item->despesa_id
            && ($row->ref_equipamento === null || (int) $row->ref_equipamento === (int) $item->tipo_container_id));
    }

    /**
     * @param  list<int>  $expenses
     * @return Collection<int, object>
     */
    private function carrierRows(CotacaoImpo $quotation, array $expenses): Collection
    {
        return $this->openRows(DB::table('fin_expenses_matrix as m'), $expenses)
            ->join('cmn_armador_porto as p', 'p.id', '=', 'm.ref_armador_porto')
            ->where('p.ref_armador', $quotation->armador_id)
            ->where('p.ref_porto', $quotation->porto_destino_id)
            ->get(['m.ref_expense', 'm.ref_equipamento']);
    }

    /**
     * @param  list<int>  $expenses
     * @return Collection<int, object>
     */
    private function brokerRows(CotacaoImpo $quotation, array $expenses): Collection
    {
        $brokerPort = DB::table('despachante_porto')->where('id_porto', $quotation->porto_destino_id)->orderBy('id')->value('id');

        if (! $brokerPort) {
            return collect();
        }

        return $this->valueRows(DB::table('matriz_despesa_despachante as m'), $expenses)
            ->where('m.ref_despachante_porto', $brokerPort)
            ->get(['m.ref_expense', 'm.ref_equipamento', 'm.expense_value', 'c.symbol']);
    }

    /**
     * @param  list<int>  $expenses
     * @return Collection<int, object>
     */
    private function clientRows(CotacaoImpo $quotation, array $expenses): Collection
    {
        return $this->valueRows(DB::table('matriz_despesa_pessoa as m'), $expenses)
            ->where('m.pessoa_id', $quotation->pessoa_id)
            ->where(fn (Builder $q) => $q->whereNull('m.porto_id')->orWhere('m.porto_id', $quotation->porto_destino_id))
            ->get(['m.ref_expense', 'm.ref_equipamento', 'm.expense_value', 'c.symbol']);
    }

    /** @param  list<int>  $expenses */
    private function valueRows(Builder $query, array $expenses): Builder
    {
        return $this->openRows($query, $expenses)
            ->join('fin_expenses as e', 'e.id', '=', 'm.ref_expense')
            ->leftJoin('cmn_currencies as c', 'c.id', '=', 'm.ref_currency')
            ->whereIn('e.operation_type', self::OPERATIONS)
            ->orderBy('m.id');
    }

    /**
     * Linhas já iniciadas e sem data final.
     *
     * @param  list<int>  $expenses
     */
    private function openRows(Builder $query, array $expenses): Builder
    {
        return $query
            ->whereIn('m.ref_expense', $expenses)
            ->where('m.due_from', '<=', today()->toDateString())
            ->whereNull('m.due_to');
    }
}
