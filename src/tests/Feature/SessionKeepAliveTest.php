<?php

namespace Tests\Feature;

use App\Filament\Pages\Financeiro\Relatorios\AccountingReports;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SessionKeepAliveTest extends TestCase
{
    use LegacySchema;

    public function test_the_keep_alive_answers_the_session_timeout_and_refuses_a_guest(): void
    {
        $this->getJson(route('session.keep-alive'))->assertUnauthorized();

        $this->actingAs($this->user('financial'))
            ->getJson(route('session.keep-alive'))
            ->assertOk()
            ->assertExactJson(['timeout' => config('session.lifetime') * 60]);
    }

    public function test_the_header_shows_the_session_countdown(): void
    {
        $this->actingAs($this->user('financial'))
            ->get(AccountingReports::getUrl())
            ->assertSee('Tempo restante da sessão', false);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
