<?php

namespace App\Actions\Booking;

use App\Models\FinExpensesValues;
use DomainException;

/**
 * vendeCusto (legado, "Vender custo" na linha da despesa): iguala a venda ao custo, valor e moeda.
 * Recusa a despesa de venda travada por vínculo financeiro; com a edição liberada, a liberação se encerra.
 * Como no legado, não grava autoria, histórico nem devolve a reserva à fila de cobrança.
 */
class SellCost
{
    public function __construct(private ExpenseLocks $locks) {}

    /** @throws DomainException */
    public function __invoke(FinExpensesValues $expense): FinExpensesValues
    {
        $lock = $this->locks->of($expense);

        if (! $lock->canEditSale()) {
            throw new DomainException($lock->saleReason());
        }

        $expense->forceFill([
            'selling_rate' => $expense->buying_rate,
            'ref_currency_sr' => $expense->ref_currency_br,
            ...($lock->released ? ['edicao_liberada' => 0, 'edicao_liberada_justificativa' => null, 'edicao_liberada_por' => null, 'edicao_liberada_em' => null] : []),
        ])->save();

        return $expense;
    }
}
