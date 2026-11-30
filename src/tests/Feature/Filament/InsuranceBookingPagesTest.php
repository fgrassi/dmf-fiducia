<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\CreateEmbarque;
use App\Filament\Resources\Embarques\Pages\EditEmbarque;
use App\Filament\Resources\Embarques\Pages\ListSeguros;
use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\Embarque;
use App\Models\InsuranceConfirmation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Concerns\BookingCreationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class InsuranceBookingPagesTest extends TestCase
{
    use BookingCreationFixture;
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->buildBookingFixture();
        $this->row('cia_seguro', ['name' => 'Seguradora']);
        $this->row('cmn_currencies', ['name' => 'Real', 'symbol' => 'R$']);
        $this->actingAs($this->author);
    }

    public function test_creates_edits_and_links_a_quotation_through_the_screens(): void
    {
        Livewire::test(ListSeguros::class)->assertActionVisible('novoSeguro');

        $quotation = $this->row('cotacao_seguro', [
            'referencia' => 'SEG-REF', 'pessoa_id' => $this->client, 'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination,
            'vendedor_id' => $this->seller, 'moeda_id' => 1, 'valor_fob' => 5000, 'valor_frete' => 400, 'despesas' => 540, 'cobertura_despesa' => 100, 'franquia' => 0,
        ]);

        Livewire::test(CreateEmbarque::class, ['operacao' => 'i', 'tipo' => 's'])
            ->fillForm(['cotacao_seguro_id' => $quotation])
            ->assertSchemaStateSet(['cliente_id' => $this->client, 'seguro.valor_fatura' => 5000])
            ->fillForm(['seguro.ref_cia_seguro' => 1])
            ->call('create')
            ->assertHasNoFormErrors();

        $booking = Embarque::where('tipo_embarque', 's')->sole();
        $this->assertStringStartsWith('SEG1-', $booking->booking);
        $this->assertEquals(5000, InsuranceConfirmation::sole()->valor_fatura);

        Livewire::test(EditEmbarque::class, ['record' => $booking->getKey()])
            ->assertSchemaStateSet(['seguro.ref_cia_seguro' => 1, 'booking' => $booking->booking])
            ->fillForm(['invoice' => 'INV7', 'seguro.valor_frete' => 90])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('INV7', $booking->fresh()->invoice);
        $this->assertEquals(90, InsuranceConfirmation::sole()->valor_frete);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->assertSee('SEG-REF')
            ->callAction('vincularCotacaoSeguro', ['cotacao_seguro_id' => $quotation])
            ->assertHasNoActionErrors();

        $this->assertEquals(400, InsuranceConfirmation::sole()->valor_frete);
        $this->assertTrue(DB::table('rastreamento')->where('assunto', 'Cotação Vinculada à Reserva')->exists());
    }

    public function test_the_quotation_link_is_only_offered_to_insurance_bookings(): void
    {
        $id = $this->row('embarque', ['booking' => 'BKG', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => $this->client]);

        Livewire::test(ViewEmbarque::class, ['record' => $id])->assertActionHidden('vincularCotacaoSeguro');
    }
}
