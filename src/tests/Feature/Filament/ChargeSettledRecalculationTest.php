<?php

namespace Tests\Feature\Filament;

use App\Actions\Cobranca\Recalculation\AfterRecalculation;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ChargeSettledRecalculationTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    public function test_manager_recalculates_a_settled_charge_with_the_justification_and_the_confirmation(): void
    {
        $this->mock(AfterRecalculation::class)->shouldReceive('__invoke')->once();
        $this->usdRate();
        $this->actingAs($this->user('financial,manager'));
        $charge = $this->charge(['status' => 3, 'payment_date' => '2026-10-20']);
        $this->item($charge, 100, currency: 2);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->assertActionVisible('recalcular')
            ->assertActionVisible('recalcularSemIof')
            ->assertActionHidden('recalcularUnir')
            ->callAction('recalcular', ['justificativa_recalculo' => 'Cotação errada', 'confirma_baixa' => false])
            ->assertHasActionErrors(['confirma_baixa']);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->callAction('recalcular', ['justificativa_recalculo' => 'Cotação errada', 'confirma_baixa' => true])
            ->assertNotified('Cobrança recalculada com sucesso!');

        $this->assertSame([0, null], [$charge->refresh()->status->value, $charge->payment_date]);
        $this->assertSame(510.0, (float) DB::table('fin_charges_items')->value('item_value'));
    }

    public function test_a_user_without_manager_or_supervisor_does_not_see_the_recalculation_of_a_settled_charge(): void
    {
        $this->actingAs($this->user('financial'));
        $charge = $this->charge(['status' => 1]);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->assertActionHidden('recalcular')
            ->assertActionHidden('recalcularSemIof')
            ->assertActionHidden('removerBaixa');
    }

    public function test_the_settlement_is_removed_from_the_header_with_justification_and_confirmation(): void
    {
        $this->actingAs($this->user('financial,manager'));
        $charge = $this->charge(['status' => 3, 'obs' => 'baixa manual']);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->callAction('removerBaixa', ['justificativa' => ''])
            ->assertHasActionErrors(['justificativa']);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->callAction('removerBaixa', ['justificativa' => 'Baixa duplicada'])
            ->assertNotified('Baixa removida. A cobrança voltou para em aberto.');

        $this->assertSame([0, null], [$charge->refresh()->status->value, $charge->obs]);
        $this->assertStringContainsString('Justificativa: Baixa duplicada', DB::table('fin_charges_log')->value('historico'));
    }

    public function test_the_receipts_section_also_removes_the_settlement(): void
    {
        $this->actingAs($this->user('financial,supervisor'));
        $charge = $this->charge(['status' => 1]);
        $file = DB::table('cmn_files')->insertGetId(['name' => 'recibo_x']);
        DB::table('fin_payment_receipt')->insert(['ref_charge' => $charge->id, 'ref_file' => $file]);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->callAction(TestAction::make('removerRecibo')->schemaComponent('recibos', schema: 'infolist'), ['justificativa' => 'x', 'confirma_arquivos' => false])
            ->assertHasActionErrors(['confirma_arquivos']);

        Livewire::test(ViewCharge::class, ['record' => $charge->id])
            ->callAction(TestAction::make('removerRecibo')->schemaComponent('recibos', schema: 'infolist'), ['justificativa' => 'Recibo errado', 'confirma_arquivos' => true])
            ->assertNotified('Baixa removida. A cobrança voltou para em aberto.');

        $this->assertSame([0, 0], [$charge->refresh()->status->value, DB::table('fin_payment_receipt')->count()]);
    }
}
