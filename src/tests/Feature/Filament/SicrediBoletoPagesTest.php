<?php

namespace Tests\Feature\Filament;

use App\Actions\Cobranca\Boleto\IssueBoleto;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Filament\Resources\EmailTexts\EmailTextResource;
use App\Filament\Resources\EmailTexts\Pages\ManageEmailTexts;
use App\Models\FinCharges;
use App\Models\FinEmailTexto;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsBoletos;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SicrediBoletoPagesTest extends TestCase
{
    use BuildsBoletos, BuildsCharges, LegacySchema;

    private FinCharges $charge;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sicredi();
        $this->charge = $this->boletoCharge();
        $this->actingAs($this->user('financial'));
    }

    public function test_issues_from_the_charge_page_and_shows_the_boleto(): void
    {
        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->assertActionVisible('gerarBoletoSicredi')
            ->callAction('gerarBoletoSicredi', ['due_date' => today()->addDays(3)->toDateString()])
            ->assertHasNoActionErrors();

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->assertSee(['Boleto Sicredi', '211001234', 'R$ 995,00', 'Baixar boleto']);
    }

    public function test_a_client_with_installments_gets_one_boleto_per_installment(): void
    {
        $this->charge->forceFill(['created_at' => today()])->save();
        DB::table('fin_clients_boleto')->update(['boletos_parcelas' => json_encode(['i' => [['prazo' => 7, 'percentual' => 33.33], ['prazo' => 14, 'percentual' => 66.67]], 'e' => []])]);

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->callAction('gerarBoletoSicredi')
            ->assertHasNoActionErrors();

        $boletos = DB::table('fin_charges_boleto_sicredi')->orderBy('parcela_indice')->get();
        $this->assertSame([1, 2], $boletos->pluck('parcela_indice')->map(fn ($i) => (int) $i)->all());
        // R$ 995,00: a última parcela fica com o resto dos centavos
        $this->assertSame([331.63, 663.37], $boletos->pluck('valor')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([today()->addDays(6)->toDateString(), today()->addDays(13)->toDateString()], $boletos->pluck('data_vencimento')->map(fn ($d) => substr($d, 0, 10))->all());
        $this->assertSame(['P000000011', 'P000000012'], $boletos->pluck('seu_numero')->all());

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->callAction('gerarBoletoSicredi')
            ->assertHasNoActionErrors();
        $this->assertSame(2, DB::table('fin_charges_boleto_sicredi')->count());

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->assertSee(['Boleto 1', 'Boleto 2', 'R$ 331,63', 'R$ 663,37']);
    }

    public function test_client_without_boleto_has_no_button(): void
    {
        DB::table('fin_clients_boleto')->update(['boleto_imp' => 0]);

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->assertActionHidden('gerarBoletoSicredi')
            ->assertDontSee('Boleto Sicredi');
    }

    public function test_a_boleto_settlement_offers_the_swap_to_bank_or_manual(): void
    {
        $this->charge->forceFill(['status' => 2])->save();

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->assertActionHasLabel('baixaBancaria', 'Trocar para Baixa Bancária')
            ->assertActionHasLabel('baixaManual', 'Trocar para Baixa Manual')
            ->assertActionHidden('baixaBoleto')
            ->mountAction('baixaBancaria')
            ->assertMountedActionModalSee('a declaração de boleto é removida');
    }

    public function test_cancel_request_from_the_charge_page(): void
    {
        $boleto = app(IssueBoleto::class)($this->charge, 1)['boleto'];

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->callAction(TestAction::make("pedirBaixaBoleto_{$boleto->id}")->schemaComponent("boleto_sicredi.boleto_{$boleto->id}", schema: 'infolist'))
            ->assertNotified('Pedido de baixa enviado à Sicredi.');

        $this->assertDatabaseHas('fin_charges_boleto_sicredi', ['status' => 'baixado']);
    }

    public function test_the_boleto_can_be_changed_from_the_charge_page(): void
    {
        $boleto = app(IssueBoleto::class)($this->charge, 1, today()->addDays(3)->toDateString())['boleto'];
        $due = today()->addDays(12)->toDateString();

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->callAction(
                TestAction::make("alterarBoleto_{$boleto->id}")->schemaComponent("boleto_sicredi.boleto_{$boleto->id}", schema: 'infolist'),
                ['data_vencimento' => $due, 'valor' => 995, 'desconto' => null, 'data_desconto' => null],
            )
            ->assertHasNoActionErrors();

        $this->assertSame($due, $boleto->fresh()->data_vencimento->toDateString());
    }

    public function test_the_recalculation_offers_the_boleto_update_only_with_an_issued_boleto(): void
    {
        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->mountAction('recalcularSemIof')
            ->assertDontSee('Atualizar o boleto Sicredi');

        app(IssueBoleto::class)($this->charge, 1);

        Livewire::test(ViewCharge::class, ['record' => $this->charge->id])
            ->mountAction('recalcularSemIof')
            ->assertMountedActionModalSee(['Atualizar o boleto Sicredi']);
    }

    public function test_list_filters_charges_by_boleto_client(): void
    {
        $without = $this->charge([], ['embarque_id' => 11, 'impor_expor' => 'e', 'cliente_id' => 20]);

        Livewire::test(ListCharges::class)
            ->filterTable('busca', ['boleto' => '1'])
            ->assertCanSeeTableRecords([$this->charge])
            ->assertCanNotSeeTableRecords([$without])
            ->filterTable('busca', ['boleto' => '0'])
            ->assertCanSeeTableRecords([$without])
            ->assertCanNotSeeTableRecords([$this->charge]);
    }

    public function test_email_texts_are_edited_and_previewed(): void
    {
        $id = DB::table('fin_email_texto')->insertGetId(['mnemonico' => 'IC_EMAIL_IMPO', 'corpo' => '<font>antigo</font>', 'ativo' => 1]);

        Livewire::test(ManageEmailTexts::class)
            ->callTableAction('edit', $id, ['corpo' => '<font color="red">reserva {{booking}}</font>'])
            ->assertHasNoTableActionErrors()
            ->mountAction('preview')
            ->setActionData(['charge' => $this->charge->id])
            ->assertMountedActionModalSee('reserva BKG10');

        $this->assertSame(['<font color="red">reserva {{booking}}</font>', 'IC_EMAIL_IMPO'], [FinEmailTexto::find($id)->corpo, FinEmailTexto::find($id)->mnemonico]);
    }

    public function test_email_texts_require_the_financial_credential(): void
    {
        $this->actingAs($this->user('comercial'))->get(EmailTextResource::getUrl())->assertForbidden();
    }
}
