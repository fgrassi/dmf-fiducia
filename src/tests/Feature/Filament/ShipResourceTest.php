<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Ships\Pages\ManageShips;
use App\Models\Navio;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ShipResourceTest extends TestCase
{
    use LegacySchema;

    public function test_creates_and_deletes_unused_record(): void
    {
        $this->actingAs($this->user('auxiliares'));

        Livewire::test(ManageShips::class)
            ->callAction('create', ['nome' => 'MSC Aurora', 'tamanho' => 366.5])
            ->assertHasNoFormErrors();

        $record = Navio::sole();
        $this->assertSame(366.5, $record->tamanho);

        Livewire::test(ManageShips::class)
            ->callTableAction(DeleteAction::class, $record);

        $this->assertNull($record->fresh());
    }

    public function test_admin_merges_selected_ships_into_the_chosen_one(): void
    {
        $this->actingAs($this->user('admin'));
        $keep = Navio::create(['nome' => 'A', 'tamanho' => 1]);
        $duplicate = Navio::create(['nome' => 'A ', 'tamanho' => 1]);
        $booking = DB::table('embarque')->insertGetId(['navio_id' => $duplicate->navio_id]);

        Livewire::test(ManageShips::class)
            ->callTableBulkAction('merge', [$keep, $duplicate], ['target' => $keep->navio_id]);

        $this->assertSame($keep->navio_id, (int) DB::table('embarque')->where('embarque_id', $booking)->value('navio_id'));
        $this->assertNull($duplicate->fresh());
    }

    private function user(string $credentials): User
    {
        return User::forceCreate(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);
    }
}
