<?php

namespace App\Actions\Booking;

use App\Models\FinExpensesValues;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Monta o ExpenseLock de várias despesas de uma vez: uma consulta por tabela de vínculo, não uma por despesa.
 */
class ExpenseLocks
{
    private const COST = [
        'Ordem de Pagamento' => [['fin_payment_order_items', 'ref_expense'], ['fin_custom_payment_order_currency_rate', 'ref_expense']],
        'Ordem de Pagamento Outros' => [['ordem_pagamento_item', 'ref_expense']],
        'Capa de Processo' => [['capa_processo_despesa_item', 'fin_expenses_values_id']],
        'Baixa de TA' => [['ta_baixa', 'fin_expenses_values_id']],
    ];

    /** Credit Note, Debit Note e Capa (receita) travam a venda sem a saída da liberação. */
    private const OTHER_SALE = [
        'Capa de Processo' => [['capa_processo_receita_item', 'fin_expenses_values_id']],
        'Credit Note' => [['fin_credit_note_items', 'ref_expense']],
        'Debit Note' => [['fin_debit_note_items', 'ref_expense']],
    ];

    public function of(FinExpensesValues $expense): ExpenseLock
    {
        return $this->for([$expense])[$expense->getKey()] ?? new ExpenseLock;
    }

    /**
     * Para quem atualiza uma despesa existente sem passar pelo formulário (importação de custos, vínculo de cotação): os
     * campos travados voltam ao valor anterior e a liberação, se havia, se encerra. Nada editável: null, e a despesa não é tocada.
     *
     * @param  array<string, mixed>  $values  colunas que seriam gravadas
     * @return ?array<string, mixed>
     */
    public function apply(FinExpensesValues $expense, array $values): ?array
    {
        $lock = $this->of($expense);

        if (! $lock->canEdit()) {
            return null;
        }

        return [...$values, ...Arr::only($expense->getAttributes(), $lock->lockedColumns()), ...($lock->released ? ExpenseLock::RELEASE_RESET : [])];
    }

    /**
     * @param  iterable<FinExpensesValues>  $expenses
     * @return array<int, ExpenseLock>
     */
    public function for(iterable $expenses): array
    {
        $released = [];

        foreach ($expenses as $expense) {
            if ($expense->exists) {
                $released[$expense->getKey()] = $expense->edicao_liberada ? ($expense->edicao_liberada_justificativa ?: '') : null;
            }
        }

        if ($released === []) {
            return [];
        }

        $ids = array_keys($released);
        $cost = $this->linked(self::COST, $ids);
        $otherSale = $this->linked(self::OTHER_SALE, $ids);
        $charges = DB::table('fin_charges_items')->whereIn('ref_expense', $ids)->get(['ref_expense', 'ref_charge'])->groupBy('ref_expense');
        $closed = $this->closedCharges($charges->flatten()->pluck('ref_charge')->unique()->all());

        $locks = [];

        foreach ($ids as $id) {
            $hasCharge = $charges->has($id);
            $other = $otherSale[$id] ?? [];
            $sale = [...($hasCharge ? ['Instrução de Cobrança'] : []), ...$other];

            $locks[$id] = new ExpenseLock(
                cost: $cost[$id] ?? [],
                sale: $this->ordered($sale),
                hasCharge: $hasCharge,
                otherSale: $other !== [],
                chargesOpen: $hasCharge && $charges[$id]->pluck('ref_charge')->intersect($closed)->isEmpty(),
                released: $released[$id] !== null,
                releaseReason: $released[$id] ?: null,
            );
        }

        return $locks;
    }

    /**
     * @param  array<string, list<array{0:string, 1:string}>>  $sources  vínculo => tabelas e colunas
     * @param  list<int>  $ids
     * @return array<int, list<string>> id da despesa => vínculos, na ordem de $sources
     */
    private function linked(array $sources, array $ids): array
    {
        $found = [];

        foreach ($sources as $label => $tables) {
            foreach ($tables as [$table, $column]) {
                foreach (DB::table($table)->whereIn($column, $ids)->pluck($column) as $id) {
                    $found[(int) $id][$label] = $label;
                }
            }
        }

        return array_map(fn (array $labels) => array_values($labels), $found);
    }

    /** IC que impede a liberação: baixada (status ≠ 0) ou com NFS-e em processamento. @param list<int> $chargeIds @return list<int> */
    private function closedCharges(array $chargeIds): array
    {
        if ($chargeIds === []) {
            return [];
        }

        return DB::table('fin_charges')->whereIn('id', $chargeIds)->where('status', '<>', 0)->pluck('id')
            ->merge(DB::table('fin_charges_nfse')->whereIn('ref_charge', $chargeIds)->whereIn('status', ['enfileirada', 'processando'])->pluck('ref_charge'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Ordem do legado para a venda: Instrução de Cobrança, Capa de Processo, Credit Note, Debit Note. @param list<string> $labels @return list<string> */
    private function ordered(array $labels): array
    {
        $order = ['Instrução de Cobrança', 'Capa de Processo', 'Credit Note', 'Debit Note'];

        return array_values(array_intersect($order, $labels));
    }
}
