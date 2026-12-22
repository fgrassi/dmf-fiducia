<?php

namespace Tests\Feature\Actions\Seguro;

use App\Actions\Booking\Creation\CreateBooking;
use App\Actions\Booking\Creation\QuotationPrefill;
use App\Actions\Booking\ImportQuotationCosts;
use App\Actions\Booking\UpdateBooking;
use App\Actions\Seguro\LinkInsuranceQuotation;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use App\Models\InsuranceConfirmation;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BookingCreationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class InsuranceBookingTest extends TestCase
{
    use BookingCreationFixture;
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->buildBookingFixture();
    }

    public function test_creates_a_standalone_insurance_with_a_generated_number_and_its_values(): void
    {
        $this->travelTo('2026-11-30 10:00');
        $this->row('seguro_booking', ['sequencia' => 2000]);
        // Cliente com seguro obrigatório não pede justificativa: a própria reserva é o seguro.
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['seguro_obrigatorio' => 's']);

        $booking = $this->insurance(['seguro' => ['ref_cia_seguro' => 3, 'valor_fatura' => '1000.50', 'ref_currency_fatura' => 2]]);

        $this->assertSame(['SEG2001-26', 's', 'i', 'n'], [$booking->booking, $booking->tipo_embarque, $booking->impor_expor, $booking->finalizado]);
        $confirmation = InsuranceConfirmation::sole();
        $this->assertEquals(
            [$booking->getKey(), 0, 3, 1000.5, 2, 0, 1],
            [$confirmation->ref_embarque, $confirmation->control, $confirmation->ref_cia_seguro, $confirmation->valor_fatura, $confirmation->ref_currency_fatura, $confirmation->despesas, $confirmation->ref_currency_despesa],
        );
        $this->assertDatabaseCount('bl', 0);
    }

    public function test_requires_the_insurance_company_without_consuming_a_number(): void
    {
        try {
            $this->insurance(['seguro' => []]);
            $this->fail('Deveria exigir a seguradora.');
        } catch (DomainException $e) {
            $this->assertSame('É necessário informar a Cia Seguro.', $e->getMessage());
        }

        $this->assertDatabaseCount('seguro_booking', 0);
    }

    public function test_editing_keeps_the_number_the_status_and_the_charge_permission(): void
    {
        $booking = $this->insurance();
        $number = $booking->booking;
        DB::table('insurance_confirmation')->update(['control' => 1]);
        DB::table('embarque')->where('embarque_id', $booking->getKey())->update(['finalizado' => 's']);

        $updated = app(UpdateBooking::class)(
            $booking->fresh(),
            $this->data(['booking' => 'OUTRO', 'invoice' => 'INV1', 'seguro' => ['ref_cia_seguro' => 4, 'valor_frete' => 80]]),
            $this->author,
        );

        $this->assertSame([$number, 'INV1', 's'], [$updated->booking, $updated->invoice, $updated->finalizado]);
        $this->assertEquals([1, 4, 80], [InsuranceConfirmation::sole()->control, InsuranceConfirmation::sole()->ref_cia_seguro, InsuranceConfirmation::sole()->valor_frete]);
    }

    public function test_linking_a_quotation_brings_route_seller_and_values_and_keeps_the_old_ones_in_the_history(): void
    {
        $booking = $this->insurance(['observacaoint' => 'Antiga <b>', 'seguro' => ['ref_cia_seguro' => 3, 'valor_fatura' => 10]]);
        $seller = $this->row('vendedor', ['nome' => 'Bia']);
        $quotation = $this->quotation(['vendedor_id' => $seller, 'porto_origem_id' => $this->destination, 'porto_destino_id' => $this->origin, 'observacao' => 'Nova']);

        app(LinkInsuranceQuotation::class)($booking, $quotation, $this->author);

        $booking->refresh();
        $this->assertEquals(
            [$quotation, $seller, $this->destination, $this->origin, 'Nova'],
            [$booking->cotacao_seguro_id, $booking->vendedor_id, $booking->porto_origem_id, $booking->porto_destino_id, $booking->observacaoint],
        );
        $this->assertEquals([3, 5000, 400, 540, 2, 2, 2], array_values(InsuranceConfirmation::sole()->only(['ref_cia_seguro', 'valor_fatura', 'valor_frete', 'despesas', 'ref_currency_fatura', 'ref_currency_frete', 'ref_currency_despesa'])));
        $history = DB::table('rastreamento')->where('assunto', 'Cotação Vinculada à Reserva')->value('historico');
        $this->assertStringContainsString('<br/>Observações: Antiga &lt;b&gt;', $history);
        $this->assertStringContainsString('<br/>Valor da Fatura: 10', $history);
    }

    public function test_a_quotation_is_refused_after_a_charge(): void
    {
        $booking = $this->insurance();
        $this->row('fin_charges', ['ref_booking' => $booking->getKey(), 'ref_type' => 1, 'created_at' => '2026-11-30']);

        $this->expectExceptionMessage('sem cobrança');

        app(LinkInsuranceQuotation::class)($booking, $this->quotation(), $this->author);
    }

    public function test_a_quotation_is_refused_to_a_user_restricted_to_the_other_operation(): void
    {
        $booking = $this->insurance();
        DB::table('usuario')->where('usuario_id', $this->author->getKey())->update(['credentials' => 'booking,export']);

        $this->expectExceptionMessage('operação sua');

        app(LinkInsuranceQuotation::class)($booking, $this->quotation(), $this->author->refresh());
    }

    /** @param  array{0: ?float, 1: ?float}  $expected [venda, compra] */
    #[DataProvider('coverages')]
    public function test_importing_the_costs_writes_the_insurance_expense_like_the_legacy(array $columns, array $expected): void
    {
        $booking = $this->insurance(['cotacao_seguro_id' => $this->quotation($columns)]);

        app(ImportQuotationCosts::class)($booking, 7);

        $expense = FinExpensesValues::sole();
        $this->assertEquals([705, 2, 2, ...$expected], [$expense->ref_expense, $expense->ref_currency_sr, $expense->ref_currency_br, $expense->selling_rate, $expense->buying_rate]);
        $this->assertEquals(['1', '1', '1'], array_values($booking->fresh()->only(['ctr_desp', 'ctr_pgto', 'ctr_pgto_outros'])));
    }

    public static function coverages(): array
    {
        return [
            'com despesa vale ela' => [['cobertura' => 90, 'cobertura_despesa' => 100, 'custo_seguro' => 60], [100, 60]],
            'só cobertura entra como compra' => [['cobertura' => 90, 'cobertura_despesa' => null, 'custo_seguro' => 60], [60, 90]],
        ];
    }

    public function test_importing_again_updates_the_same_expense_without_erasing_the_typed_cost(): void
    {
        $quotation = $this->quotation();
        $booking = $this->insurance(['cotacao_seguro_id' => $quotation]);
        $other = $this->row('fin_expenses_values', ['ref_embarque' => $booking->getKey(), 'ref_expense' => 10]);
        app(ImportQuotationCosts::class)($booking, 7);
        DB::table('fin_expenses_values')->where('ref_expense', 705)->update(['buying_rate' => 55, 'billing' => 'c']);
        DB::table('cotacao_seguro')->update(['cobertura_despesa' => 120]);

        $this->assertNull(app(ImportQuotationCosts::class)->warning($booking), 'o seguro não apaga despesas');
        app(ImportQuotationCosts::class)($booking->fresh(), 8);

        $this->assertSame(2, FinExpensesValues::count());
        $this->assertNotNull(FinExpensesValues::find($other));
        $expense = FinExpensesValues::where('ref_expense', 705)->sole();
        $this->assertEquals([120, 55, 'c', 7, 8], [$expense->selling_rate, $expense->buying_rate, $expense->billing, $expense->created_by, $expense->updated_by]);
    }

    public function test_importing_again_is_refused_when_the_insurance_expense_has_nothing_editable(): void
    {
        $booking = $this->insurance(['cotacao_seguro_id' => $this->quotation()]);
        app(ImportQuotationCosts::class)($booking, 7);
        $expense = FinExpensesValues::where('ref_expense', 705)->sole();
        DB::table('ta_baixa')->insert(['fin_expenses_values_id' => $expense->getKey(), 'embarque_id' => $booking->getKey(), 'valor_ta' => 1, 'taxa' => 1, 'valor_pago' => 1, 'data_pagamento' => '2026-11-01']);
        DB::table('fin_credit_note_items')->insert(['ref_credit_note' => 1, 'ref_expense' => $expense->getKey()]);
        DB::table('cotacao_seguro')->update(['cobertura_despesa' => 500]);

        try {
            app(ImportQuotationCosts::class)($booking->fresh(), 8);
            $this->fail('Esperava DomainException.');
        } catch (DomainException $e) {
            $this->assertStringStartsWith('O custo não pode ser alterado porque a despesa está vinculada a Baixa de TA.', $e->getMessage());
        }

        $this->assertSame(100.0, (float) $expense->fresh()->selling_rate);
    }

    public function test_the_form_is_prefilled_from_the_quotation(): void
    {
        $fields = app(QuotationPrefill::class)('i', 's', $this->quotation());

        $this->assertEquals(
            [$this->client, [$this->contact], 5000, 2],
            [$fields['cliente_id'], $fields['contacts.cliente'], $fields['seguro.valor_fatura'], $fields['seguro.ref_currency_despesa']],
        );
    }

    private function quotation(array $overrides = []): int
    {
        return $this->row('cotacao_seguro', [
            'referencia' => 'SEG-REF', 'pessoa_id' => $this->client, 'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination,
            'vendedor_id' => $this->seller, 'moeda_id' => 2, 'valor_fob' => 5000, 'valor_frete' => 400, 'despesas' => 540,
            'cobertura_despesa' => 100, ...$overrides,
        ]);
    }

    private function data(array $overrides = []): array
    {
        return $this->bookingData([
            'pessoa_id_representante' => null,
            'insurance' => null,
            'seguro' => ['ref_cia_seguro' => 3],
            ...$overrides,
        ]);
    }

    private function insurance(array $overrides = []): Embarque
    {
        return app(CreateBooking::class)($this->data([...$overrides, 'booking' => null]), 'i', 's', $this->author);
    }
}
