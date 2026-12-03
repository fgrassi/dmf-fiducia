<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\NfseRules\Pages\ManageNfseRules;
use App\Models\FinClientsNfseRegra;
use App\Models\User;
use Filament\Actions\EditAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class NfseRuleResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert(['pessoa_id' => 100, 'nome' => 'Cliente']);
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'financial'])));
    }

    public function test_editing_a_rule_into_an_operation_the_client_already_has_is_refused(): void
    {
        DB::table('fin_clients_nfse_regra')->insert([
            ['id' => 1, 'ref_client' => 100, 'impor_expor' => 'i', 'tomador' => 'bl', 'justificativa' => 'impo'],
            ['id' => 2, 'ref_client' => 100, 'impor_expor' => 'e', 'tomador' => 'bl', 'justificativa' => 'expo'],
        ]);

        Livewire::test(ManageNfseRules::class)
            ->callTableAction(EditAction::class, FinClientsNfseRegra::find(2), ['impor_expor' => 'i'])
            ->assertHasFormErrors(['impor_expor' => 'unique']);

        $this->assertSame('e', FinClientsNfseRegra::find(2)->impor_expor);
    }
}
