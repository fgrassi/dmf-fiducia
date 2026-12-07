<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Correios\CorreioResource;
use App\Filament\Resources\Correios\Pages\ListCorreios;
use App\Filament\Resources\Correios\Pages\ViewCorreio;
use App\Filament\Resources\Correios\RelationManagers\BookingsRelationManager;
use App\Models\ControleCorreio;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CorreioResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('fin_expenses')->insert(['id' => 1082, 'name' => 'CORREIO', 'ref_currency' => 1]);
        DB::table('estados')->insert(['estados_id' => 4, 'paises_id' => 3, 'nome' => 'RIO GRANDE DO SUL', 'uf' => 'RS']);
        DB::table('embarque')->insert([['embarque_id' => 10, 'booking' => 'BKG-10'], ['embarque_id' => 11, 'booking' => 'BKG-11']]);
    }

    public function test_only_auxiliares_opens_the_list(): void
    {
        $this->actingAs($this->user('financial'))->get(CorreioResource::getUrl())->assertForbidden();
        $this->actingAs($this->user('auxiliares'))->get(CorreioResource::getUrl())->assertOk();
    }

    public function test_creates_a_sedex_with_bookings_and_lists_newest_first(): void
    {
        $this->actingAs($this->user('auxiliares'));
        $old = ControleCorreio::create(['data_envio' => '2026-01-01', 'destinatario' => 'ANTIGO', 'estados_id' => 4, 'num_sedex' => 'A']);

        Livewire::test(ListCorreios::class)
            ->callAction('incluir', ['destinatario' => 'NOVO', 'estados_id' => 4, 'data_envio' => '2026-12-01', 'formulario' => 'n', 'valor' => 40, 'bookings' => [10, 11]])
            ->assertHasNoActionErrors();

        $new = ControleCorreio::where('destinatario', 'NOVO')->first();
        $this->assertSame(2, $new->bookings()->count());
        Livewire::test(ListCorreios::class)->assertCanSeeTableRecords([$new, $old], inOrder: true);
    }

    public function test_edits_the_sedex_and_adds_then_removes_a_booking(): void
    {
        $this->actingAs($this->user('auxiliares'));
        $mailing = ControleCorreio::create(['data_envio' => '2026-12-01', 'destinatario' => 'X', 'estados_id' => 4, 'num_sedex' => 'A', 'valor' => 10, 'formulario' => 'n']);

        Livewire::test(ViewCorreio::class, ['record' => $mailing->getKey()])
            ->callAction('editar', ['destinatario' => 'Y', 'estados_id' => 4, 'data_envio' => '2026-12-02', 'formulario' => 'n', 'valor' => 10])
            ->assertHasNoActionErrors();
        $this->assertSame('Y', $mailing->fresh()->destinatario);

        $page = Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $mailing, 'pageClass' => ViewCorreio::class]);
        $page->callAction(TestAction::make('incluir')->table(), ['booking_id' => 10]);
        $link = $mailing->bookings()->first();
        $this->assertSame(10, $link->embarque_id);
        $page->callAction(TestAction::make('remover')->table($link));
        $this->assertSame(0, $mailing->bookings()->count());
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
