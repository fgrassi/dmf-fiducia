<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\ReleaseExpenseEdit;
use App\Actions\Booking\SaveExpense;
use App\Actions\Booking\SellCost;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ExpenseLockTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    private Embarque $booking;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-22 10:00');
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']]);
        DB::table('fin_expenses')->insert(['id' => 500, 'name' => 'Documentação']);
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'impor_expor' => 'e', 'tipo_embarque' => 'm']);
        $this->booking = Embarque::find(10);
    }

    private function expense(array $attributes = []): FinExpensesValues
    {
        return FinExpensesValues::find(DB::table('fin_expenses_values')->insertGetId([
            'ref_embarque' => 10, 'ref_expense' => 500, 'billing' => 'p', 'ref_due_to' => 7, 'ref_currency_br' => 2, 'buying_rate' => 100, 'ref_currency_sr' => 2, 'selling_rate' => 150, ...$attributes,
        ]));
    }

    /** IC em aberto com a despesa. */
    private function inCharge(FinExpensesValues $expense, array $charge = []): int
    {
        $charge = $this->charge($charge);
        DB::table('fin_charges_items')->insert(['ref_charge' => $charge->id, 'ref_expense' => $expense->getKey(), 'ref_currency' => 2, 'created_at' => '2026-12-01']);

        return $charge->id;
    }

    private function link(string $table, string $column, FinExpensesValues $expense, array $row = []): void
    {
        DB::table($table)->insert([...$row, $column => $expense->getKey()]);
    }

    private function data(array $overrides = []): array
    {
        return ['ref_expense' => 500, 'billing' => 'p', 'ref_due_to' => 7, 'ref_currency_br' => 2, 'buying_rate' => 100, 'ref_currency_sr' => 2, 'selling_rate' => 150, ...$overrides];
    }

    private function save(FinExpensesValues $expense, array $overrides): FinExpensesValues
    {
        return app(SaveExpense::class)($this->booking, $this->data($overrides), $expense->fresh(), 7)->fresh();
    }

    public function test_an_expense_with_nothing_editable_is_refused(): void
    {
        $expense = $this->expense();
        $this->link('ta_baixa', 'fin_expenses_values_id', $expense, ['embarque_id' => 10, 'valor_ta' => 1, 'taxa' => 1, 'valor_pago' => 1, 'data_pagamento' => '2026-12-01']);
        $this->link('capa_processo_receita_item', 'fin_expenses_values_id', $expense, ['capa_processo_id' => 1, 'nome' => 'x', 'valor' => 1]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('O custo não pode ser alterado porque a despesa está vinculada a Baixa de TA. A venda não pode ser alterada porque a despesa está vinculada a Capa de Processo.');

        $this->save($expense, ['buying_rate' => 1]);
    }

    public function test_sell_cost_is_refused_while_the_sale_is_locked_and_ends_the_release(): void
    {
        $expense = $this->expense(['buying_rate' => 80]);
        $this->inCharge($expense);

        try {
            app(SellCost::class)($expense);
            $this->fail('Esperava DomainException.');
        } catch (DomainException $e) {
            $this->assertStringStartsWith('A venda não pode ser alterada porque a despesa está vinculada a Instrução de Cobrança.', $e->getMessage());
        }

        app(ReleaseExpenseEdit::class)->release([$expense->id], 'Igualar a venda ao custo', $this->user('manager'));
        app(SellCost::class)($expense->fresh());

        $this->assertSame([80.0, 0], [$expense->fresh()->selling_rate, $expense->fresh()->edicao_liberada]);
    }

    public function test_the_release_is_refused_outside_the_rules(): void
    {
        $release = app(ReleaseExpenseEdit::class);
        $finance = $this->user('financial');
        $charged = $this->expense();
        $this->inCharge($charged);
        $paid = $this->expense();
        $this->inCharge($paid, ['status' => 1]);
        $processing = $this->expense();
        $this->inCharge($processing);
        DB::table('fin_charges_nfse')->insert(['ref_charge' => DB::table('fin_charges_items')->where('ref_expense', $processing->id)->value('ref_charge'), 'id_externo' => 'x', 'status' => 'processando']);
        $withNote = $this->expense();
        $this->inCharge($withNote);
        $this->link('fin_debit_note_items', 'ref_expense', $withNote, ['ref_debit_note' => 1]);
        $free = $this->expense();

        $cases = [
            [[$charged->id], 'Justificativa curta', $this->user('operacao'), 'Somente o Financeiro pode liberar ou revogar a edição de despesas.'],
            [[$charged->id], 'curta', $finance, 'A justificativa deve ter no mínimo 15 caracteres.'],
            [[], 'Justificativa suficiente', $finance, 'Selecione ao menos uma despesa.'],
            [[$paid->id], 'Justificativa suficiente', $finance, 'Documentação: não é possível liberar a edição.'],
            [[$processing->id, $withNote->id, $free->id], 'Justificativa suficiente', $finance, 'Documentação: não é possível liberar a edição. Documentação: não é possível liberar a edição. Documentação: não é possível liberar a edição.'],
            [[9999], 'Justificativa suficiente', $finance, 'Despesa #9999 não encontrada.'],
        ];

        foreach ($cases as [$ids, $justification, $user, $message]) {
            try {
                $release->release($ids, $justification, $user);
                $this->fail("Esperava DomainException: {$message}");
            } catch (DomainException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }

        $this->assertSame(0, (int) DB::table('fin_expenses_values')->sum('edicao_liberada'));
    }
}
