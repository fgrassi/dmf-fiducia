<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\DeleteExpense;
use App\Models\FinExpensesValues;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DeleteExpenseTest extends TestCase
{
    use LegacySchema;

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
