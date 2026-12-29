<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Reserva\FavoriteBookings;
use App\Filament\Pages\Reserva\PriorityBookings;
use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\Embarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class FavoriteAndPriorityPagesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
    }

    public function test_the_star_of_the_booking_feeds_the_favorites_page(): void
    {
        [$starred, $other] = [$this->booking(), $this->booking()];

        Livewire::test(ViewEmbarque::class, ['record' => $starred->getKey()])->callAction('favorito');

        Livewire::test(FavoriteBookings::class)
            ->assertCanSeeTableRecords([$starred])
            ->assertCanNotSeeTableRecords([$other])
            ->callTableAction('remover', $starred)
            ->assertCanNotSeeTableRecords([$starred]);

        $this->assertDatabaseCount('embarque_favorito', 0);
    }

    public function test_the_priority_leaves_the_menu_and_enters_the_open_import_list(): void
    {
        $booking = $this->booking();
        $closed = $this->booking(['flag_prioritario' => 1, 'finalizado' => 'e']);
        $bl = DB::table('bl')->insertGetId(['embarque_id' => $booking->getKey(), 'status' => 0]);
        DB::table('container')->insert(['bl_id' => $bl, 'numero' => 'MSKU1234567']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('definirPrioritario')
            ->assertHasNoActionErrors();

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->assertSee('Embarque prioritário')
            ->assertActionHidden('definirPrioritario');

        Livewire::test(PriorityBookings::class)
            ->assertCanSeeTableRecords([$booking->fresh()])
            ->assertCanNotSeeTableRecords([$closed])
            ->assertSee('MSKU1234567');
    }

    public function test_the_lists_need_the_booking_credential(): void
    {
        DB::table('usuario')->update(['credentials' => 'financial']);
        $this->actingAs(User::first());

        $this->assertFalse(FavoriteBookings::canAccess());
        $this->assertFalse(PriorityBookings::canAccess());
    }

    private function booking(array $columns = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => uniqid('B'), 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 1, 'finalizado' => 'n', ...$columns]));
    }
}
