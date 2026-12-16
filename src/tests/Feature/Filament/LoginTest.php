<?php

namespace Tests\Feature\Filament;

use App\Filament\Auth\Login;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use LegacySchema;

    public function test_panel_asks_for_the_legacy_login_without_remember_me(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertSeeLivewire(Login::class)
            ->assertSee('data.login', false)
            ->assertDontSee('data.remember', false);
    }

    public function test_signs_in_with_the_legacy_login_and_password(): void
    {
        $user = $this->user();

        $this->attempt('segredo')->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($user);
    }

    #[TestWith(['errada', 1])]
    #[TestWith(['segredo', 0])]
    public function test_rejects_wrong_password_and_inactive_users(string $password, int $status): void
    {
        $this->user(['status' => $status]);

        $this->attempt($password)->assertSee('Login incorreto ou usuário bloqueado.');

        $this->assertGuest();
    }

    #[TestWith([null])]
    #[TestWith([2])]
    public function test_rejects_user_whose_companies_do_not_have_the_manager_application(?int $application): void
    {
        $this->user(application: $application);

        $this->attempt('segredo')->assertSee('Login incorreto ou usuário bloqueado.');

        $this->assertGuest();
    }

    public function test_unknown_login_gets_the_same_message_as_a_blocked_user(): void
    {
        $this->attempt('segredo')->assertSee('Login incorreto ou usuário bloqueado.');
    }

    #[TestWith([0, 1])]
    #[TestWith([null, 1])]
    #[TestWith([1, 2])]
    public function test_wrong_password_counts_one_failed_attempt(?int $before, int $after): void
    {
        $user = $this->user(['ctr_bloqueio' => $before]);

        $this->attempt('errada');

        $this->assertSame($after, (int) $user->refresh()->ctr_bloqueio);
    }

    public function test_third_wrong_password_blocks_the_user_even_with_the_right_password_afterwards(): void
    {
        $this->user(['ctr_bloqueio' => 2]);

        $this->attempt('errada')->assertSee('Login incorreto ou usuário bloqueado.');
        $this->attempt('segredo')->assertSee('Login incorreto ou usuário bloqueado.');

        $this->assertGuest();
    }

    public function test_right_password_keeps_the_failed_attempts_count(): void
    {
        $user = $this->user(['ctr_bloqueio' => 2]);

        $this->attempt('segredo')->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertSame(2, (int) $user->refresh()->ctr_bloqueio);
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
