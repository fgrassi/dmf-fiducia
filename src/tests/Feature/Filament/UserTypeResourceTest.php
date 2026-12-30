<?php

namespace Tests\Feature\Filament;

use App\Actions\Users\SaveUserType;
use App\Filament\Resources\UserTypes\Pages\ManageUserTypes;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class UserTypeResourceTest extends TestCase
{
    use LegacySchema;

    public function test_deleting_a_type_removes_its_application_links(): void
    {
        $this->actingAs($this->user('auxiliares'));
        $companyApplication = DB::table('pessoa_aplicacao')->insertGetId(['aplicacao_id' => 1, 'pessoa_id' => 1]);
        $type = app(SaveUserType::class)(['nome' => 'Agente', 'aplicacoes' => [$companyApplication]]);

        Livewire::test(ManageUserTypes::class)
            ->callTableAction(DeleteAction::class, $type);

        $this->assertNull($type->fresh());
        $this->assertSame(0, DB::table('pessoa_aplicacao_tipo_usuario')->count());
        $this->assertSame(0, DB::table('item_aplicacao')->count());
    }

    private function user(string $credentials): User
    {
        return User::forceCreate(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);
    }
}
