<?php

namespace Tests\Feature\Filament;

use App\Filament\Auth\Login;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use LegacySchema;

    public function test_third_wrong_password_blocks_the_user_even_with_the_right_password_afterwards(): void
    {
        $this->user(['ctr_bloqueio' => 2]);

        $this->attempt('errada')->assertSee('Login incorreto ou usuário bloqueado.');
        $this->attempt('segredo')->assertSee('Login incorreto ou usuário bloqueado.');

        $this->assertGuest();
    }

    private function attempt(string $password): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm(['login' => 'ana', 'password' => $password])
            ->call('authenticate');
    }

    /**
     * @param  array<string, int|null>  $attributes
     * @param  int|null  $application  aplicação da empresa do usuário (1: gerenciador); null: sem empresa
     */
    private function user(array $attributes = [], ?int $application = 1): User
    {
        $id = DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => Hash::make('segredo'), 'status' => 1, ...$attributes]);

        if ($application) {
            DB::table('pessoa_usuario')->insert(['usuario_id' => $id, 'pessoa_id' => 10]);
            DB::table('pessoa_aplicacao')->insert(['pessoa_id' => 10, 'aplicacao_id' => $application]);
        }

        return User::find($id);
    }
}
