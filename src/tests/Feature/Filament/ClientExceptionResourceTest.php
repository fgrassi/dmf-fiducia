<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ClientExceptions\Pages\ManageClientExceptions;
use App\Models\FinClientsException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ClientExceptionResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert(['pessoa_id' => 5, 'nome' => 'Cliente A', 'cnpj' => '123']);
    }

    public function test_adds_client_with_author(): void
    {
        $user = $this->user();
        $this->actingAs($user);

        Livewire::test(ManageClientExceptions::class)
            ->callAction('create', ['ref_client' => 5, 'justificativa' => 'Recalcula antes'])
            ->assertHasNoFormErrors();

        $row = FinClientsException::sole();
        $this->assertSame([5, 'Recalcula antes', $user->usuario_id], [(int) $row->ref_client, $row->justificativa, (int) $row->created_by]);
        $this->assertNotNull($row->created_at);
    }

    private function user(string $credentials = 'financial'): User
    {
        $id = DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);

        return User::find($id);
    }
}
