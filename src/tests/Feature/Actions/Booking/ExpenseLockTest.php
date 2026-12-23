<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\ExpenseLocks;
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

    public function test_the_lock_follows_the_financial_links(): void
    {
        $free = $this->expense();
        $order = $this->expense();
        $this->link('ordem_pagamento_item', 'ref_expense', $order, ['ordem_pagamento_id' => 1, 'ref_currency' => 1, 'created_at' => '2026-12-01']);
        $charged = $this->expense();
        $this->inCharge($charged);
        $note = $this->expense();
        $this->inCharge($note);
        $this->link('fin_credit_note_items', 'ref_expense', $note, ['ref_credit_note' => 1]);

        $locks = app(ExpenseLocks::class)->for(FinExpensesValues::all());

        $this->assertSame([true, true, true, true], [$locks[$free->id]->canEditCost(), $locks[$free->id]->canEditSale(), $locks[$free->id]->canDelete(), $locks[$free->id]->canEdit()]);
        $this->assertSame([false, true, false], [$locks[$order->id]->canEditCost(), $locks[$order->id]->canEditSale(), $locks[$order->id]->canEditIdentification()]);
        $this->assertSame('O custo não pode ser alterado porque a despesa está vinculada a Ordem de Pagamento Outros.', $locks[$order->id]->costReason());
        $this->assertSame([true, false], [$locks[$charged->id]->canEditCost(), $locks[$charged->id]->canEditSale()]);
        $this->assertSame('A venda não pode ser alterada porque a despesa está vinculada a Instrução de Cobrança. O Financeiro pode liberar a edição.', $locks[$charged->id]->saleReason());
        $this->assertSame('A venda não pode ser alterada porque a despesa está vinculada a Instrução de Cobrança e Credit Note.', $locks[$note->id]->saleReason());
        $this->assertFalse($locks[$note->id]->canRelease());
    }

    public function test_saving_keeps_the_locked_cost_and_identification_and_changes_the_free_sale(): void
    {
        $expense = $this->expense();
        $this->link('ordem_pagamento_item', 'ref_expense', $expense, ['ordem_pagamento_id' => 1, 'ref_currency' => 1, 'created_at' => '2026-12-01']);

        $saved = $this->save($expense, ['buying_rate' => 999, 'ref_currency_br' => 1, 'selling_rate' => 180, 'billing' => 'c', 'ref_due_to' => 3]);

        $this->assertSame([100.0, 2, 180.0, 'p', 7], [$saved->buying_rate, $saved->ref_currency_br, $saved->selling_rate, $saved->billing, $saved->ref_due_to]);
    }

    public function test_saving_keeps_the_sale_locked_by_the_charge_until_the_finance_releases_it(): void
    {
        $expense = $this->expense();
        $this->inCharge($expense);

        $saved = $this->save($expense, ['buying_rate' => 110, 'selling_rate' => 999, 'ref_currency_sr' => 1]);

        $this->assertSame([110.0, 150.0, 2], [$saved->buying_rate, $saved->selling_rate, $saved->ref_currency_sr]);

        app(ReleaseExpenseEdit::class)->release([$expense->id], 'Venda lançada errada pelo comercial', $this->user('financial'));
        $saved = $this->save($expense, ['selling_rate' => 175]);

        $this->assertSame([175.0, 0, null, null, null], [$saved->selling_rate, $saved->edicao_liberada, $saved->edicao_liberada_justificativa, $saved->edicao_liberada_por, $saved->edicao_liberada_em]);
    }

    public function test_the_release_stops_working_once_the_charge_is_no_longer_open(): void
    {
        $expense = $this->expense();
        $chargeId = $this->inCharge($expense);
        app(ReleaseExpenseEdit::class)->release([$expense->id], 'Venda lançada errada pelo comercial', $this->user('financial'));
        $this->assertTrue(app(ExpenseLocks::class)->of($expense->fresh())->canEditSale());

        DB::table('fin_charges')->where('id', $chargeId)->update(['status' => 1]);

        $lock = app(ExpenseLocks::class)->of($expense->fresh());
        $this->assertFalse($lock->canEditSale());
        $this->assertSame('A venda não pode ser alterada porque a despesa está vinculada a Instrução de Cobrança. A liberação do Financeiro não vale mais porque a Instrução de Cobrança deixou de estar em aberto.', $lock->saleReason());

        $saved = $this->save($expense, ['selling_rate' => 999]);
        $this->assertSame(150.0, $saved->selling_rate);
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

    public function test_the_finance_releases_and_revokes_with_justification_and_history(): void
    {
        $expense = $this->expense();
        $chargeId = $this->inCharge($expense);
        $release = app(ReleaseExpenseEdit::class);

        $message = $release->release([$expense->id], ' Comercial lançou a venda errada ', $this->user('financial'));

        $this->assertSame('1 despesa(s) liberada(s) para edição. Após o ajuste, recalcule a Instrução de Cobrança.', $message);
        $row = DB::table('fin_expenses_values')->first();
        $this->assertSame([1, 'Comercial lançou a venda errada'], [(int) $row->edicao_liberada, $row->edicao_liberada_justificativa]);
        $this->assertNotNull($row->edicao_liberada_em);
        $this->assertSame('Liberação de edição de despesa', DB::table('rastreamento')->value('assunto'));
        $this->assertStringContainsString('liberada pelo Financeiro. Justificativa: Comercial lançou a venda errada', DB::table('fin_charges_log')->where('ref_charge', $chargeId)->value('historico'));

        $this->assertSame('1 liberação(ões) de edição revogada(s).', $release->revoke([$expense->id], $this->user('admin')));
        $this->assertSame(0, (int) DB::table('fin_expenses_values')->value('edicao_liberada'));
        $this->assertStringContainsString('revogada pelo Financeiro.', DB::table('fin_charges_log')->orderByDesc('id')->value('historico'));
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

    public function test_a_refused_expense_is_reported_next_to_the_released_one(): void
    {
        $charged = $this->expense();
        $this->inCharge($charged);
        $free = $this->expense();

        $message = app(ReleaseExpenseEdit::class)->release([$charged->id, $free->id], 'Justificativa suficiente', $this->user('financial'));

        $this->assertSame('1 despesa(s) liberada(s) para edição. Após o ajuste, recalcule a Instrução de Cobrança. Documentação: não é possível liberar a edição.', $message);
    }
}
