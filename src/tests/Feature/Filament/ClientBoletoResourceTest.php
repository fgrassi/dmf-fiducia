<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ClientBoletos\Pages\ManageClientBoletos;
use App\Models\FinClientsBoleto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ClientBoletoResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert(['pessoa_id' => 5, 'nome' => 'Cliente A', 'cnpj' => '123']);
    }

    public function test_creates_negotiation_for_client(): void
    {
        $this->actingAs($this->user());

        Livewire::test(ManageClientBoletos::class)
            ->callAction('create', ['ref_client' => 5, 'prazo' => '30 dias', 'prazo_imp' => 30, 'prazo_exp' => 0, 'boleto_imp' => 1, 'boleto_exp' => 0, 'boleto_automatico_imp' => 1])
            ->assertHasNoFormErrors();

        $row = FinClientsBoleto::sole();
        $this->assertSame([5, 30, 1, 1, 0], [(int) $row->ref_client, (int) $row->prazo_imp, (int) $row->boleto_imp, (int) $row->boleto_automatico_imp, (int) $row->boleto_automatico_exp]);
    }

    public function test_installments_are_saved_per_operation_and_must_sum_100(): void
    {
        $this->actingAs($this->user());
        $base = ['ref_client' => 5, 'prazo_imp' => 30, 'boleto_imp' => 1];
        $half = [['prazo' => '7', 'percentual' => '50'], ['prazo' => '14', 'percentual' => '50,00']];

        Livewire::test(ManageClientBoletos::class)
            ->callAction('create', $base + ['parcelas_i' => [['prazo' => '7', 'percentual' => '60'], ['prazo' => '14', 'percentual' => '30']]])
            ->assertHasFormErrors(['parcelas_i']);
        Livewire::test(ManageClientBoletos::class)
            ->callAction('create', $base + ['parcelas_i' => [['prazo' => '7', 'percentual' => '100']]])
            ->assertHasFormErrors(['parcelas_i']);
        $this->assertSame(0, FinClientsBoleto::count());

        Livewire::test(ManageClientBoletos::class)
            ->callAction('create', $base + ['parcelas_i' => $half, 'parcelas_e' => []])
            ->assertHasNoFormErrors();

        $row = FinClientsBoleto::sole();
        $this->assertSame(['i' => [['prazo' => 7, 'percentual' => 50], ['prazo' => 14, 'percentual' => 50]], 'e' => []], json_decode($row->boletos_parcelas, true));
        $this->assertSame('7 dias 50% + 14 dias 50%', $row->installmentsSummary('i'));
        $this->assertSame('', $row->installmentsSummary('e'));

        Livewire::test(ManageClientBoletos::class)
            ->callTableAction('edit', $row, ['parcelas_i' => []])
            ->assertHasNoTableActionErrors();
        $this->assertNull($row->fresh()->boletos_parcelas);
    }

    public function test_requires_client(): void
    {
        $this->actingAs($this->user());

        Livewire::test(ManageClientBoletos::class)
            ->callAction('create', ['ref_client' => null])
            ->assertHasFormErrors(['ref_client' => 'required']);
    }

    public function test_hides_rows_without_client(): void
    {
        $this->actingAs($this->user());
        $withClient = FinClientsBoleto::forceCreate(['ref_client' => 5]);
        $orphan = FinClientsBoleto::forceCreate(['ref_client' => null]);

        Livewire::test(ManageClientBoletos::class)
            ->assertCanSeeTableRecords([$withClient])
            ->assertCanNotSeeTableRecords([$orphan]);
    }

    public function test_removal_requires_justification_and_notifies_finance(): void
    {
        $this->actingAs($this->user());
        $row = FinClientsBoleto::forceCreate(['ref_client' => 5, 'prazo_imp' => 30]);

        Livewire::test(ManageClientBoletos::class)
            ->assertCanSeeTableRecords([$row])
            ->callTableAction('remover', $row, ['justificativa' => ''])
            ->assertHasTableActionErrors(['justificativa' => 'required']);

        Livewire::test(ManageClientBoletos::class)
            ->callTableAction('remover', $row, ['justificativa' => 'Cliente encerrou o prazo']);

        $this->assertNull($row->fresh());
        $this->assertSame(['Remoção de Prazo Negociado de Cliente: Cliente A'], $this->sentSubjects()->all());
    }

    private function user(): User
    {
        $id = DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'financial']);

        return User::find($id);
    }
}
