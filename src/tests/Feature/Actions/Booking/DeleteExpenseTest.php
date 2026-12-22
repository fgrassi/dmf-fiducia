<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\DeleteExpense;
use App\Models\FinExpensesValues;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DeleteExpenseTest extends TestCase
{
    use LegacySchema;

    public function test_deletes_a_free_expense_and_records_it_in_the_history(): void
    {
        $this->travelTo('2026-10-29 10:00');
        DB::table('fin_expenses')->insert(['id' => 500, 'name' => 'Documentação']);
        $expense = $this->expense(['ref_expense' => 500, 'billing' => 'p']);

        app(DeleteExpense::class)($expense, 7);

        $this->assertModelMissing($expense);
        $this->assertSame(['Apagado: Despesa', 'd', 10, 7], [DB::table('rastreamento')->value('assunto'), DB::table('rastreamento')->value('evento'), (int) DB::table('rastreamento')->value('ref_embarque'), (int) DB::table('rastreamento')->value('created_by')]);
        $this->assertStringContainsString('<p>Despesa: Documentação</p>', DB::table('rastreamento')->value('historico'));
    }

    #[DataProvider('documents')]
    public function test_blocks_an_expense_linked_to_a_financial_document(string $table, string $column, array $row, string $document): void
    {
        $expense = $this->expense();
        DB::table($table)->insert([...$row, $column => $expense->getKey()]);

        $this->assertBlocked($expense, "Esta despesa não pode ser excluída porque está vinculada a {$document}.");
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}> */
    public static function documents(): array
    {
        return [
            'cobrança' => ['fin_charges_items', 'ref_expense', ['ref_charge' => 1, 'ref_currency' => 1, 'created_at' => '2026-10-01'], 'Instrução de Cobrança'],
            'ordem de pagamento' => ['fin_payment_order_items', 'ref_expense', ['ref_payment_order' => 1, 'ref_bl' => 1, 'ref_currency' => 1, 'created_at' => '2026-10-01'], 'Ordem de Pagamento'],
            'ordem de pagamento outros' => ['ordem_pagamento_item', 'ref_expense', ['ordem_pagamento_id' => 1, 'ref_currency' => 1, 'created_at' => '2026-10-01'], 'Ordem de Pagamento Outros'],
            'nota de crédito' => ['fin_credit_note_items', 'ref_expense', ['ref_credit_note' => 1], 'Credit Note'],
            'nota de débito' => ['fin_debit_note_items', 'ref_expense', ['ref_debit_note' => 1], 'Debit Note'],
            'capa de processo (despesa)' => ['capa_processo_despesa_item', 'fin_expenses_values_id', ['capa_processo_id' => 1, 'nome' => 'x', 'valor' => 1], 'Capa de Processo'],
            'capa de processo (receita)' => ['capa_processo_receita_item', 'fin_expenses_values_id', ['capa_processo_id' => 1, 'nome' => 'x', 'valor' => 1], 'Capa de Processo'],
            'baixa de TA' => ['ta_baixa', 'fin_expenses_values_id', ['embarque_id' => 10, 'valor_ta' => 1, 'taxa' => 1, 'valor_pago' => 1, 'data_pagamento' => '2026-10-01'], 'Baixa de TA'],
        ];
    }

    public function test_lists_every_link_in_the_message(): void
    {
        $expense = $this->expense();
        DB::table('fin_charges_items')->insert(['ref_expense' => $expense->getKey(), 'ref_charge' => 1, 'ref_currency' => 1, 'created_at' => '2026-10-01']);
        DB::table('fin_credit_note_items')->insert(['ref_expense' => $expense->getKey(), 'ref_credit_note' => 1]);
        DB::table('ta_baixa')->insert(['fin_expenses_values_id' => $expense->getKey(), 'embarque_id' => 10, 'valor_ta' => 1, 'taxa' => 1, 'valor_pago' => 1, 'data_pagamento' => '2026-10-01']);

        $this->assertBlocked($expense, 'Esta despesa não pode ser excluída porque está vinculada a Instrução de Cobrança, Credit Note e Baixa de TA.');
    }

    public function test_blocks_a_freight_that_still_has_its_arbitrary_fee(): void
    {
        $freight = $this->expense(['ref_expense' => 1]);
        $fee = $this->expense(['ref_expense' => 33]);

        $this->assertBlocked($freight, 'Não é possível remover esta despesa pois há uma despesa de Arbitrary Fee vinculada a ela.');

        app(DeleteExpense::class)($fee, 7);
        app(DeleteExpense::class)($freight, 7);

        $this->assertSame(0, FinExpensesValues::count());
    }

    private function assertBlocked(FinExpensesValues $expense, string $message): void
    {
        try {
            app(DeleteExpense::class)($expense, 7);
            $this->fail('A despesa deveria ter sido bloqueada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertModelExists($expense);
            $this->assertSame(0, DB::table('rastreamento')->count());
        }
    }

    /** @param  array<string, mixed>  $attributes */
    private function expense(array $attributes = []): FinExpensesValues
    {
        return FinExpensesValues::find(DB::table('fin_expenses_values')->insertGetId(['ref_embarque' => 10, ...$attributes]));
    }
}
