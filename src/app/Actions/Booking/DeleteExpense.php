<?php

namespace App\Actions\Booking;

use App\Models\FinExpensesValues;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * updateEmbarqueExpenses act=3 (legado): exclui a despesa da reserva e registra "Apagado: Despesa".
 * Bloqueia se houver Arbitrary Fee ligada ao frete, ou qualquer vínculo financeiro (cobrança, ordem de pagamento, nota, capa, baixa de TA).
 */
class DeleteExpense
{
    /** tabela de itens => documento (ImportQuotationCosts usa para saber o que prende a despesa) */
    public const USED_IN = [
        'fin_charges_items' => 'uma Cobrança',
        'fin_payment_order_items' => 'uma Ordem de Pagamento',
        'fin_credit_note_items' => 'uma Nota de Crédito',
        'fin_debit_note_items' => 'uma Nota de Débito',
    ];

    public function __construct(private ExpenseTracking $tracking, private ExpenseLocks $locks) {}

    /** @throws DomainException */
    public function __invoke(FinExpensesValues $expense, int $userId): void
    {
        $this->ensureCanDelete($expense);

        DB::transaction(function () use ($expense, $userId) {
            ($this->tracking)($expense->getAttributes(), 'd', null, $userId);
            $expense->delete();
        });
    }

    /** @throws DomainException */
    public function ensureCanDelete(FinExpensesValues $expense): void
    {
        $fee = SaveExpense::arbitraryFeeOf((int) $expense->ref_expense);

        if ($fee && FinExpensesValues::where('ref_embarque', $expense->ref_embarque)->where('ref_expense', $fee)->exists()) {
            throw new DomainException('Não é possível remover esta despesa pois há uma despesa de Arbitrary Fee vinculada a ela.');
        }

        if (($reason = $this->locks->of($expense)->deleteReason()) !== '') {
            throw new DomainException($reason);
        }
    }
}
