<?php

namespace Tests\Feature\Filament;

use App\Actions\Expenses\ExportExpenseCategories;
use App\Filament\Resources\ExpenseAccounts\Pages\ManageExpenseAccounts;
use App\Filament\Resources\ExpenseCategories\Pages\ManageExpenseCategories;
use App\Models\CategoriaDespesa;
use App\Models\PlanoContaDespesa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ExpenseAccountResourceTest extends TestCase
{
    use LegacySchema;

    public function test_the_code_keeps_only_digits_the_name_goes_uppercase_and_the_code_is_unique(): void
    {
        $this->actingAs($this->user());

        Livewire::test(ManageExpenseAccounts::class)
            ->callAction('create', ['codigo' => '1.2-3', 'classificacao' => ' 3.1.2 ', 'nome' => ' Aluguel ação '])
            ->assertHasNoFormErrors();

        $account = PlanoContaDespesa::sole();
        $this->assertSame(['123', '3.1.2', 'ALUGUEL AÇÃO'], [$account->codigo, $account->classificacao, $account->nome]);
        $this->assertSame('123 - ALUGUEL AÇÃO', $account->label());

        Livewire::test(ManageExpenseAccounts::class)
            ->callAction('create', ['codigo' => '123', 'nome' => 'Outra'])
            ->assertHasFormErrors(['codigo' => 'unique']);

        Livewire::test(ManageExpenseAccounts::class)
            ->callAction('create', ['codigo' => 'abc', 'nome' => 'Outra'])
            ->assertHasFormErrors(['codigo']);
    }

    public function test_a_category_gets_its_account_in_the_list_and_the_xls_lists_code_and_name(): void
    {
        $this->actingAs($this->user());
        $account = PlanoContaDespesa::create(['codigo' => '0075', 'nome' => 'ENERGIA']);
        $category = CategoriaDespesa::create(['nome' => 'Luz']);
        CategoriaDespesa::create(['nome' => 'Agua']);

        Livewire::test(ManageExpenseCategories::class)
            ->assertSee('Conta contábil')
            ->callAction('exportXls')
            ->assertFileDownloaded();

        Livewire::test(ManageExpenseCategories::class)
            ->call('updateTableColumnState', 'plano_conta_despesa_id', (string) $category->getKey(), $account->getKey());

        $this->assertSame($account->getKey(), $category->fresh()->plano_conta_despesa_id);

        $sheet = app(ExportExpenseCategories::class)->build()->getActiveSheet();

        $this->assertSame([['Categoria', 'Código', 'Conta contábil'], ['Agua', '', ''], ['Luz', '0075', 'ENERGIA']], $sheet->toArray(null, true, false, false));
        $this->assertSame('s', $sheet->getCell('B3')->getDataType());
    }

    private function user(): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'director']));
    }
}
