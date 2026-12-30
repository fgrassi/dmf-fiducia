<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Cargos\Pages\ManageCargos;
use App\Models\Cargo;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CargoResourceTest extends TestCase
{
    use LegacySchema;

    public function test_creates_and_deletes_unused_record(): void
    {
        $this->actingAs($this->user('usuario'));

        Livewire::test(ManageCargos::class)
            ->callAction('create', ['nome' => 'Analista'])
            ->assertHasNoFormErrors();

        $record = Cargo::sole();

        Livewire::test(ManageCargos::class)
            ->callTableAction(DeleteAction::class, $record);

        $this->assertNull($record->fresh());
    }

    private function user(string $credentials): User
    {
        return User::forceCreate(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);
    }
}
