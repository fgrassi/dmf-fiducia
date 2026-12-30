<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PersonExpenses\Pages\ManagePersonExpenses;
use App\Models\MatrizDespesaPessoa;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PersonExpenseResourceTest extends TestCase
{
    use LegacySchema;

    private int $person;

    private int $expense;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-25');
        $this->person = DB::table('pessoa')->insertGetId(['nome' => 'ACME']);
        $this->expense = DB::table('fin_expenses')->insertGetId(['name' => 'THC']);
        DB::table('cmn_currencies')->insert(['id' => 1, 'name' => 'Real', 'symbol' => 'BRL']);
    }

    public function test_the_value_is_edited_in_the_row_by_users_with_the_company_credential_only(): void
    {
        $row = $this->row(['expense_value' => 100]);

        $this->actingAs($this->user('empresa'));
        $this->page()->call('updateTableColumnState', 'expense_value', $row->getKey(), '123.45');
        $row = $row->fresh();
        $this->assertSame(123.45, (float) $row->expense_value);
        $this->assertNotNull($row->updated_by);

        $this->actingAs($this->user('booking', 'outra'));
        $this->page()
            ->assertCanSeeTableRecords([$row])
            ->call('updateTableColumnState', 'expense_value', $row->getKey(), '999');
        $this->assertSame(123.45, (float) $row->fresh()->expense_value);
    }

    public function test_the_header_action_adds_and_the_row_action_edits_and_deletes(): void
    {
        $this->actingAs($this->user('empresa'));
        $old = $this->row();

        $this->page()
            ->callAction('create', $this->data(['expense_value' => 150, 'due_from' => '2026-11-25']))
            ->assertHasNoFormErrors();

        $new = MatrizDespesaPessoa::where('expense_value', 150)->firstOrFail();
        $this->assertSame('2026-11-25', substr($old->fresh()->due_to, 0, 10));

        $this->page()
            ->callAction(TestAction::make('edit')->table($new), ['expense_value' => 175])
            ->assertHasNoFormErrors()
            ->callAction(TestAction::make('delete')->table($new))
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('matriz_despesa_pessoa', ['id' => $new->getKey()]);
    }

    private function page()
    {
        return Livewire::test(ManagePersonExpenses::class);
    }

    /** @param  array<string, mixed>  $attributes */
    private function data(array $attributes = []): array
    {
        return $attributes + ['pessoa_id' => $this->person, 'ref_expense' => $this->expense, 'ref_currency' => 1, 'billing' => 'p', 'impor_expor' => 'i', 'expense_value' => 100, 'due_from' => '2026-11-01'];
    }

    /** @param  array<string, mixed>  $attributes */
    private function row(array $attributes = []): MatrizDespesaPessoa
    {
        return MatrizDespesaPessoa::create($attributes + $this->data() + ['created_at' => '2026-01-01', 'created_by' => 1]);
    }

    private function user(string $credentials, string $login = 'ana'): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => $login, 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
