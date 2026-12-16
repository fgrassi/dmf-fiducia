<?php

namespace Tests\Feature\Filament;

use App\Actions\Menu\MenuFavorites;
use App\Filament\Livewire\MenuFavorites as Component;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class MenuFavoritesTest extends TestCase
{
    use LegacySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking']));
        $this->actingAs($this->user);
    }

    public function test_the_star_adds_and_removes_the_open_screen_without_repeating_it(): void
    {
        $component = Livewire::test(Component::class, ['name' => 'Booking', 'url' => '/admin/embarques'])->assertSet('starred', false);

        $component->call('toggle')->assertSet('starred', true)->assertSee('Booking');
        $this->assertDatabaseCount('menu_favorito', 1);

        $component->call('toggle')->assertSet('starred', false);
        $this->assertDatabaseCount('menu_favorito', 0);
    }

    public function test_each_user_sees_and_removes_only_their_own_shortcuts(): void
    {
        DB::table('menu_favorito')->insert([
            ['usuario_id' => $this->user->getKey(), 'nome' => 'Booking', 'url' => '/admin/embarques'],
            ['usuario_id' => $this->user->getKey(), 'nome' => 'Dashboard', 'url' => '/admin'],
            ['usuario_id' => 999, 'nome' => 'Do outro', 'url' => '/admin/embarques'],
            // Linha antiga do legado: aponta para uma tela que não existe no painel novo.
            ['usuario_id' => $this->user->getKey(), 'nome' => 'Tela antiga', 'url' => '/embarque/index'],
        ]);

        $component = Livewire::test(Component::class)->assertSee('Booking')->assertDontSee('Tela antiga')->assertDontSee('Do outro');

        $component->call('remove', DB::table('menu_favorito')->where('usuario_id', 999)->value('menu_favorito_id'));
        $this->assertDatabaseHas('menu_favorito', ['nome' => 'Do outro']);

        $this->assertSame(['Booking', 'Dashboard'], app(MenuFavorites::class)->listing($this->user)->pluck('nome')->all());
    }

    public function test_the_sidebar_shows_the_menu_of_favorites(): void
    {
        $this->get('/admin')->assertOk()->assertSee('data-favorite-url', false);
    }

    public function test_the_star_shows_up_only_on_screens_that_are_menu_items(): void
    {
        $this->get('/admin/booking/reservas')->assertOk()->assertSee('data-favorite-url="/admin/booking/reservas"', false);
    }

    public function test_on_a_tab_the_star_marks_the_menu_item_of_the_group(): void
    {
        $this->get('/admin/booking/favoritos')->assertOk()->assertSee('data-favorite-url="/admin/booking/reservas"', false);
    }
}
