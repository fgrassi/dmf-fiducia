<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Cities\Pages\ManageCities;
use App\Filament\Resources\Countries\Pages\ManageCountries;
use App\Filament\Resources\Ports\Pages\ManagePorts;
use App\Filament\Resources\States\Pages\ManageStates;
use App\Models\Cidade;
use App\Models\Estado;
use App\Models\Pais;
use App\Models\Porto;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class LocationResourcesTest extends TestCase
{
    use LegacySchema;

    public function test_creates_country_state_and_city(): void
    {
        $this->actingAs($this->user('localidade'));

        Livewire::test(ManageCountries::class)
            ->callAction('create', ['nome' => 'Brasil', 'uncode' => 'BR'])
            ->assertHasNoFormErrors();
        $country = Pais::sole();

        Livewire::test(ManageStates::class)
            ->callAction('create', ['nome' => 'Santa Catarina', 'uf' => 'SC', 'paises_id' => $country->paises_id])
            ->assertHasNoFormErrors();
        $state = Estado::sole();

        Livewire::test(ManageCities::class)
            ->callAction('create', ['nome' => 'Itajaí', 'estados_id' => $state->estados_id])
            ->assertHasNoFormErrors();

        $this->assertSame($state->estados_id, Cidade::sole()->estado->estados_id);
    }

    public function test_creates_port_and_blocks_delete_when_used_in_shipment(): void
    {
        $this->actingAs($this->user('localidade'));
        $country = Pais::create(['nome' => 'Brasil']);

        Livewire::test(ManagePorts::class)
            ->callAction('create', ['nome' => 'Itajaí', 'tipo' => 'p', 'ref_pais' => $country->paises_id, 'uncode' => 'BRITJ'])
            ->assertHasNoFormErrors();
        $port = Porto::sole();

        Livewire::test(ManagePorts::class)
            ->callAction('create', ['nome' => '', 'tipo' => null, 'ref_pais' => null])
            ->assertHasFormErrors(['nome' => 'required', 'tipo' => 'required', 'ref_pais' => 'required']);

        DB::table('embarque')->insert(['porto_descarga' => $port->porto_id]);
        Livewire::test(ManagePorts::class)->assertTableActionHidden(DeleteAction::class, $port);
        DB::table('embarque')->delete();
        Livewire::test(ManagePorts::class)->assertTableActionVisible(DeleteAction::class, $port);
    }

    private function user(string $credentials): User
    {
        return User::forceCreate(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);
    }
}
