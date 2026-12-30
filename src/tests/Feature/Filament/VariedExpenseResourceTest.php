<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\VariedExpenses\Pages\ManageVariedExpenses;
use App\Models\FinDespesasVariadas;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class VariedExpenseResourceTest extends TestCase
{
    use LegacySchema;

    public function test_creates_a_note_in_open_status(): void
    {
        $this->actingAs($this->user('financial'));
        $this->booking();

        Livewire::test(ManageVariedExpenses::class)
            ->callAction(TestAction::make('create'), [
                'embarque_id' => 10, 'booking' => 'BKG10', 'agente_id' => 5, 'data_despesa' => '2026-10-10', 'tipo_nota' => '1', 'impor_expor' => 'e',
                'cmn_currencies_id' => 2, 'valor' => 55, 'invoice' => 'I1',
            ])
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('fin_despesas_variadas', ['booking' => 'BKG10', 'agente_id' => 5, 'tipo_nota' => '1', 'valor' => 55, 'status_pagamento' => 0, 'status_enviado' => 0]);
    }

    public function test_removes_a_note(): void
    {
        $this->actingAs($this->user('financial'));
        $expense = $this->expense();

        Livewire::test(ManageVariedExpenses::class)
            ->callAction(TestAction::make('remover')->table($expense));

        $this->assertDatabaseMissing('fin_despesas_variadas', ['fin_despesas_variadas_id' => $expense->getKey()]);
    }

    private function booking(): void
    {
        $this->people();
        DB::table('pessoa')->insert(['pessoa_id' => 7, 'nome' => 'Cliente Sete']);
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'master_bl' => 'MBL10', 'house_bl' => 'HBL10', 'cliente_id' => 7, 'pessoa_id_representante' => 5, 'impor_expor' => 'e']);
    }

    private function people(): void
    {
        DB::table('pessoa')->insertOrIgnore([['pessoa_id' => 5, 'nome' => 'Agente Um'], ['pessoa_id' => 6, 'nome' => 'Agente Dois']]);
        DB::table('pessoa_tipo_pessoa')->insertOrIgnore([['pessoa_id' => 5, 'tipo_pessoa_id' => 1], ['pessoa_id' => 6, 'tipo_pessoa_id' => 1]]);
        DB::table('cmn_currencies')->insertOrIgnore(['id' => 2, 'name' => 'Dolar', 'symbol' => 'US$']);
    }

    /** @param array<string, mixed> $attributes */
    private function expense(array $attributes = []): FinDespesasVariadas
    {
        $this->people();

        return FinDespesasVariadas::create($attributes + [
            'agente_id' => 5, 'cmn_currencies_id' => 2, 'data_despesa' => '2026-10-10', 'booking' => 'BKG', 'valor' => 10,
            'impor_expor' => 'i', 'tipo_nota' => '2', 'status_pagamento' => 0, 'status_enviado' => 0,
        ]);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
