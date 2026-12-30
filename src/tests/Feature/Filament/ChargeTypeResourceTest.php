<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ChargeTypes\Pages\ManageChargeTypes;
use App\Models\FinChargesTypes;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ChargeTypeResourceTest extends TestCase
{
    use LegacySchema;

    public function test_creates_and_deletes_unused_type(): void
    {
        $this->actingAs($this->user('admin'));

        Livewire::test(ManageChargeTypes::class)
            ->callAction('create', ['name' => 'Frete'])
            ->assertHasNoFormErrors();

        $type = FinChargesTypes::sole();

        Livewire::test(ManageChargeTypes::class)
            ->callTableAction(DeleteAction::class, $type);

        $this->assertNull($type->fresh());
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
