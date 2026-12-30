<?php

namespace Tests\Feature\Actions\Seguro;

use App\Actions\Booking\Creation\CreateBooking;
use App\Actions\Booking\ImportQuotationCosts;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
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
