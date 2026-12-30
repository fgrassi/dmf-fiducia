<?php

namespace Tests\Feature\Filament;

use App\Actions\Financeiro\ExportTaReport;
use App\Actions\Financeiro\GiveTaPayment;
use App\Actions\Financeiro\TaReport as TaReportQuery;
use App\Filament\Pages\Financeiro\Relatorios\TaReport;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class TaReportTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    /** Reserva com TA de 10 USD por unidade e 10 unidades: total de 100 USD. */
    private function booking(int $id, ?string $booking = null, array $shipment = [], float $unit = 10, int $quantity = 10): int
    {
        DB::table('embarque')->insert(['embarque_id' => $id, 'booking' => $booking ?? "BKG{$id}", 'finalizado' => 'n', 'saida_prevista' => '2026-11-01', ...$shipment]);
        DB::table('mercadoria')->insert(['embarque_id' => $id, 'quantidade' => $quantity]);

        return DB::table('fin_expenses_values')->insertGetId(['ref_embarque' => $id, 'ref_expense' => 1916, 'ref_due_to' => 7, 'buying_rate' => $unit, 'ref_currency_br' => 2]);
    }

    private function payment(int $expenseId, int $bookingId, float $ta, float $rate, ?int $orderId = null): void
    {
        DB::table('ta_baixa')->insert(['fin_expenses_values_id' => $expenseId, 'embarque_id' => $bookingId, 'ordem_pagamento_id' => $orderId, 'valor_ta' => $ta, 'taxa' => $rate, 'valor_pago' => $ta * $rate, 'data_pagamento' => '2026-10-10']);
    }

    /** @return list<string> */
    private function bookings(array $filters = []): array
    {
        return app(TaReportQuery::class)($filters)->pluck('booking')->all();
    }

    public function test_opens_for_manager_director_or_financial_with_supervisor(): void
    {
        $this->actingAs($this->user('financial'))->get(TaReport::getUrl())->assertForbidden();
        $this->actingAs($this->user('financial,supervisor'))->get(TaReport::getUrl())->assertOk();
        $this->actingAs($this->user('manager'))->get(TaReport::getUrl())->assertOk();
        $this->actingAs($this->user('director'))->get(TaReport::getUrl())->assertOk();
    }

    public function test_filters_by_paid_and_received(): void
    {
        $this->booking(1, 'NONE');
        $partial = $this->booking(2, 'PARTIAL');
        $this->payment($partial, 2, 40, 5);
        DB::table('regra_despesa_cobranca_item')->insert(['despesa_id' => 7, 'regra_despesa_cobranca_id' => 4]);
        $freight = DB::table('fin_expenses_values')->insertGetId(['ref_expense' => 7, 'ref_embarque' => 2]);
        $charge = $this->charge(['status' => 1], ['embarque_id' => 2]);
        DB::table('fin_charges_items')->insert(['ref_charge' => $charge->id, 'ref_expense' => $freight, 'ref_currency' => 2, 'created_at' => '2026-10-20']);

        $this->assertSame(['PARTIAL'], $this->bookings(['pago' => 'p']));
        $this->assertSame(['NONE'], $this->bookings(['pago' => 'n']));
        $this->assertSame(['PARTIAL'], $this->bookings(['recebido' => 's']));
        $this->assertSame(['NONE'], $this->bookings(['recebido' => 'n']));
    }

    public function test_give_payment_reuses_the_item_sums_payments_and_settles_the_order(): void
    {
        $this->booking(1);
        $give = app(GiveTaPayment::class);

        $give([1 => 250], 5, 7);
        $this->assertSame(0, (int) DB::table('ordem_pagamento')->value('status'));

        $give([1 => 300], 6, 7);

        $this->assertSame(1, DB::table('ordem_pagamento')->count());
        $this->assertSame(1, DB::table('ordem_pagamento_item')->count());
        $this->assertEquals(550, DB::table('ordem_pagamento_item')->value('item_value'));
        $this->assertEquals(6, DB::table('ordem_pagamento_item')->value('current_rate_value'));
        $this->assertEquals(550, DB::table('ordem_pagamento')->value('total_value'));
        $this->assertSame(1, (int) DB::table('ordem_pagamento')->value('status'));
        $this->assertSame('Sim', app(TaReportQuery::class)()->first()['embarque_pago']);
    }

    public function test_give_payment_skips_the_bad_bookings_and_reports_them(): void
    {
        $this->booking(1, 'GOOD');
        $this->booking(2, 'OVER');

        $result = app(GiveTaPayment::class)([1 => 50, 2 => 5000, 3 => 10], 5, 7);

        $this->assertSame(1, $result['processed']);
        $this->assertSame(['Booking OVER: o valor pago excede o saldo.', 'Booking 3: embarque não encontrado.'], $result['errors']);
        $this->assertSame(1, DB::table('ta_baixa')->count());
        $this->assertSame(1, DB::table('ordem_pagamento')->count());
    }

    public function test_give_payment_refuses_and_writes_nothing_when_no_booking_passes(): void
    {
        $this->booking(1, 'OVER');
        $give = app(GiveTaPayment::class);

        try {
            $give([1 => 5000], 5, 7);
            $this->fail('Esperava recusa.');
        } catch (DomainException $e) {
            $this->assertSame('Booking OVER: o valor pago excede o saldo.', $e->getMessage());
        }

        $this->assertSame(0, DB::table('ta_baixa')->count());
        $this->assertSame(0, DB::table('ordem_pagamento')->count());

        $this->expectExceptionMessage('Informe uma taxa de câmbio válida.');
        $give([1 => 50], 0, 7);
    }

    public function test_bulk_action_suggests_the_values_and_gives_the_payment(): void
    {
        $this->actingAs($this->user('manager'));
        $this->booking(1, 'BKG-A');
        $this->booking(2, 'BKG-B');

        Livewire::test(TaReport::class)
            ->assertDontSee(['BKG-A', 'BKG-B'])
            ->call('applyTableFilters')
            ->assertSee(['BKG-A', 'BKG-B'])
            ->selectTableRecords([1])
            ->callAction(TestAction::make('baixar')->table()->bulk(), ['taxa' => 5, 'pagamentos' => [['embarque_id' => 1, 'valor_pago' => 250]]])
            ->assertHasNoFormErrors();

        $this->assertSame([1], DB::table('ta_baixa')->pluck('embarque_id')->map(fn ($id) => (int) $id)->all());
        $this->assertEquals(50, DB::table('ta_baixa')->value('valor_ta'));
    }

    public function test_excel_has_the_columns_and_the_total_row(): void
    {
        $this->booking(1, 'BKG-A', ['saida_efetiva' => '2026-11-03']);
        $this->booking(2, 'BKG-B');

        $sheet = app(ExportTaReport::class)->build(app(TaReportQuery::class)())->getActiveSheet();

        $this->assertSame('Valor TA R$', $sheet->getCell('O1')->getValue());
        $this->assertSame('BKG-A', $sheet->getCell('B2')->getValue());
        $this->assertSame('03/11/2026', $sheet->getCell('G2')->getValue());
        $this->assertSame(0.0, (float) $sheet->getCell('M2')->getValue());
        $this->assertNotNull($sheet->getCell('M2')->getValue(), 'zero é zero, não célula vazia');
        $this->assertSame('Total', $sheet->getCell('A4')->getValue());
        $this->assertEquals(200, $sheet->getCell('I4')->getValue());
    }
}
