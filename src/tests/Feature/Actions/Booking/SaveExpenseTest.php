<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\SaveExpense;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SaveExpenseTest extends TestCase
{
    use LegacySchema;

    private const USD = 2;

    private const THC = 12;

    public function test_air_import_does_not_require_selling_and_derives_it_from_profit(): void
    {
        $booking = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'a']);

        $expense = app(SaveExpense::class)($booking, $this->data(['buying_rate' => 100, 'selling_rate' => null, 'ref_currency_sr' => null, 'profit' => 25, 'ref_currency_br' => self::USD]), null, 7);

        $this->assertSame([125.0, self::USD], [$expense->selling_rate, $expense->ref_currency_sr]);
    }

    public function test_air_booking_rejects_selling_by_value_and_percentage_together(): void
    {
        $booking = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'a']);

        $this->assertRejects($booking, $this->data(['selling_rate' => 150, 'selling_rate_perc' => 10]), 'Preencha a venda em valor OU percentual!');
    }

    public function test_import_fees_must_be_in_reais_but_exports_are_free(): void
    {
        $import = $this->booking(['impor_expor' => 'i']);
        $export = $this->booking(['impor_expor' => 'e']);

        $this->assertRejects($import, $this->data(['ref_expense' => self::THC, 'ref_currency_br' => 1, 'ref_currency_sr' => self::USD]), 'Essa taxa deve ser lançada com a moeda de Compra e Venda em R$!');
        $expense = app(SaveExpense::class)($export, $this->data(['ref_expense' => self::THC, 'ref_currency_br' => self::USD, 'ref_currency_sr' => self::USD]), null, 7);
        $this->assertModelExists($expense);
    }

    public function test_weight_measure_expense_needs_both_minimums(): void
    {
        $booking = $this->booking();
        DB::table('fin_expenses')->insert(['id' => 600, 'name' => 'Frete LCL', 'ref_unity' => 3]);

        $this->assertRejects($booking, $this->data(['ref_expense' => 600, 'br_min' => 10]), 'Para despesas do tipo W/M é preciso informar a Venda Mínima!');
        $this->assertRejects($booking, $this->data(['ref_expense' => 600, 'sr_min' => 10]), 'Para despesas do tipo W/M é preciso informar o Custo Mínimo!');
        $this->assertModelExists(app(SaveExpense::class)($booking, $this->data(['ref_expense' => 600, 'br_min' => 10, 'sr_min' => 12]), null, 7));
    }

    public function test_arbitrary_fee_needs_a_freight_with_the_same_selling_currency(): void
    {
        $booking = $this->booking();
        $this->freight($booking, 1, self::USD);

        $this->assertRejects($booking, $this->data(['ref_expense' => 33, 'ref_currency_sr' => 3]), 'Não é possível cadastrar esta despesa. É necessário ter um Frete com o mesmo tipo de cobrança e moeda de venda cadastrado!');
        $this->assertRejects($booking, $this->data(['ref_expense' => 33, 'ref_currency_sr' => self::USD, 'ref_equipment' => 5]), 'Não é possível cadastrar esta despesa. É necessário ter um Frete com o mesmo tipo de cobrança, moeda de venda e equipamento cadastrado!');
        $this->assertModelExists(app(SaveExpense::class)($booking, $this->data(['ref_expense' => 33, 'ref_currency_sr' => self::USD]), null, 7));
    }

    public function test_expense_1916_is_forced_to_pp_dmf_without_selling_whatever_is_sent(): void
    {
        $booking = $this->booking();

        $expense = app(SaveExpense::class)($booking, $this->data(['ref_expense' => 1916, 'billing' => 'c', 'ref_due_to' => 3, 'selling_rate' => 90, 'ref_currency_sr' => self::USD, 'sr_min' => 5, 'agreement' => true]), null, 7);

        $this->assertSame(['p', 7, '1', '1', null, null, null, null], [$expense->billing, $expense->ref_due_to, $expense->ctrl3, $expense->all_in, $expense->selling_rate, $expense->ref_currency_sr, $expense->sr_min, $expense->agreement]);
    }

    public function test_alerts_finance_only_for_imports_with_notes_and_an_expense_of_group_12(): void
    {
        $booking = $this->booking(['impor_expor' => 'i', 'booking' => 'IMP9']);
        DB::table('grupo_despesa_despesa')->insert(['grupo_despesa_id' => 12, 'despesa_id' => 500]);
        $this->expenseType(500, 'Documentação');
        $data = $this->data(['ref_expense' => 500]);

        app(SaveExpense::class)($booking, $data, null, 7);
        $this->assertSame([], $this->sentSubjects()->all());

        DB::table('fin_debit_notes')->insert(['ref_embarque' => $booking->getKey(), 'ref_agente' => 1, 'created_at' => '2026-10-01', 'created_by' => 1]);
        app(SaveExpense::class)($booking, $data, null, 7);

        $this->assertSame(['[FINANCEIRO] Alerta de Alterações: IMP9'], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $data */
    private function assertRejects(Embarque $booking, array $data, string $message): void
    {
        $before = FinExpensesValues::count();

        try {
            app(SaveExpense::class)($booking, $data, null, 7);
            $this->fail('A despesa deveria ter sido recusada.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($before, FinExpensesValues::count());
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function data(array $overrides = []): array
    {
        return [
            'ref_expense' => 500,
            'billing' => 'p',
            'ref_due_to' => 7,
            'ref_currency_br' => self::USD,
            'buying_rate' => 100,
            'ref_currency_sr' => self::USD,
            'selling_rate' => 150,
            ...$overrides,
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Embarque
    {
        DB::table('cmn_currencies')->insertOrIgnore([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD'], ['id' => 3, 'name' => 'Euro', 'symbol' => 'EUR']]);

        return Embarque::find(DB::table('embarque')->insertGetId([...['booking' => 'BKG', 'impor_expor' => 'e', 'tipo_embarque' => 'm'], ...$attributes]));
    }

    private function expenseType(int $id, string $name): void
    {
        DB::table('fin_expenses')->insertOrIgnore(['id' => $id, 'name' => $name]);
    }

    private function freight(Embarque $booking, int $expense, int $currency): void
    {
        DB::table('fin_expenses_values')->insert(['ref_embarque' => $booking->getKey(), 'ref_expense' => $expense, 'ref_currency_sr' => $currency]);
    }
}
