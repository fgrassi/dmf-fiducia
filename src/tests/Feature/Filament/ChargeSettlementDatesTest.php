<?php

namespace Tests\Feature\Filament;

use App\Actions\Cobranca\Settlement\BoletoSettlement;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ChargeSettlementDatesTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    public function test_manager_edits_the_boleto_due_date_and_the_payment_date_on_the_page(): void
    {
        $this->actingAs($this->user('financial,manager'));
        $charge = $this->charge(['status' => 2, 'payment_date' => '2026-10-20', 'payment_confirmation' => '2026-10-30']);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->assertSee(['Vencimento do boleto', '30/10/2026', '20/10/2026'])
            ->callAction(TestAction::make('editar_payment_confirmation')->schemaComponent('payment_confirmation', schema: 'infolist'), ['payment_confirmation' => '2026-11-03'])
            ->assertNotified('Vencimento do boleto: data atualizada.')
            ->callAction(TestAction::make('editar_payment_date')->schemaComponent('payment_date', schema: 'infolist'), ['payment_date' => '2026-10-22'])
            ->assertNotified('Data de Pagamento: data atualizada.');

        $row = DB::table('fin_charges')->first();
        $this->assertSame(['2026-11-03', '2026-10-22'], [substr($row->payment_confirmation, 0, 10), substr($row->payment_date, 0, 10)]);
        $this->assertSame(2, DB::table('fin_charges_log')->count());
    }

    public function test_a_user_without_manager_or_supervisor_cannot_edit_the_dates(): void
    {
        $this->actingAs($this->user('financial'));
        $charge = $this->charge(['status' => 1, 'payment_date' => '2026-10-20']);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->assertActionHidden(TestAction::make('editar_payment_date')->schemaComponent('payment_date', schema: 'infolist'));
    }

    public function test_the_declaration_pdf_is_regenerated_from_the_page(): void
    {
        $this->actingAs($this->user('financial'));
        $charge = $this->charge(['status' => 2, 'payment_confirmation' => '2026-10-30']);
        $declarationId = DB::table('fin_payment_boleto')->insertGetId(['ref_charge' => $charge->id, 'due_to' => '2026-10-30', 'ref_file' => 1]);
        $this->mock(BoletoSettlement::class)->shouldReceive('regenerateDeclaration')->once()
            ->withArgs(fn ($record, $id) => $record->is($charge) && $id === $declarationId);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->callAction(TestAction::make('substituirDeclaracao')->schemaComponent('declaracoes', schema: 'infolist'))
            ->assertNotified('PDF da declaração gerado novamente com os dados atuais. Nenhum e-mail foi enviado.');
    }
}
