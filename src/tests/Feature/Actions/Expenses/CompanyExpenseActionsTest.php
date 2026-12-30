<?php

namespace Tests\Feature\Actions\Expenses;

use App\Actions\Expenses\ManageExpenseFiles;
use App\Actions\Expenses\MergeExpenseCategories;
use App\Actions\Expenses\MergeSuppliers;
use App\Actions\Expenses\SaveExpense;
use App\Models\CategoriaDespesa;
use App\Models\Despesa;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CompanyExpenseActionsTest extends TestCase
{
    use LegacySchema;

    public function test_new_expense_is_open_and_signed_by_the_user(): void
    {
        $expense = app(SaveExpense::class)($this->data(), 7);

        $this->assertSame(Despesa::STATUS_OPEN, $expense->status);
        $this->assertSame(7, $expense->created_by);
        $this->assertSame(7, $expense->usuario_id);
        $this->assertNotNull($expense->created_at);
    }

    public function test_editing_keeps_a_closed_expense_closed_and_does_not_touch_the_author(): void
    {
        $expense = $this->expense(['status' => Despesa::STATUS_CLOSED, 'created_by' => 3]);

        app(SaveExpense::class)(['valor' => 99.5], 7, $expense);

        $expense->refresh();
        $this->assertSame(99.5, (float) $expense->valor);
        $this->assertSame(Despesa::STATUS_CLOSED, $expense->status);
        $this->assertSame(3, $expense->created_by);
        $this->assertNull($expense->updated_by);
    }

    public function test_attach_stores_with_a_clean_dated_name_and_remove_only_unlinks(): void
    {
        Storage::fake('tracking_uploads');
        $this->travelTo('2026-11-04 08:05:00');
        $expense = $this->expense();

        $names = app(ManageExpenseFiles::class)->attach($expense, [UploadedFile::fake()->create('Nota fiscal ç 1.pdf', 5)]);

        $this->assertSame(['041126805_Nota_fiscal__1.pdf'], $names);
        Storage::disk('tracking_uploads')->assertExists('despesa/041126805_Nota_fiscal__1.pdf');

        app(ManageExpenseFiles::class)->remove($expense, [$expense->files()->value('arquivo_despesa_id')]);

        $this->assertSame(0, $expense->files()->count());
        Storage::disk('tracking_uploads')->assertExists('despesa/041126805_Nota_fiscal__1.pdf');
    }

    public function test_attach_rejects_scripts_and_double_extensions_before_storing_anything(): void
    {
        Storage::fake('tracking_uploads');
        $expense = $this->expense();

        foreach (['shell.php', 'x.phtml', 'a.php.txt', 'sem-extensao'] as $bad) {
            try {
                app(ManageExpenseFiles::class)->attach($expense, [UploadedFile::fake()->create('ok.pdf', 1), UploadedFile::fake()->create($bad, 1)]);
                $this->fail("{$bad} foi aceito");
            } catch (DomainException) {
            }
        }

        $this->assertSame([], Storage::disk('tracking_uploads')->allFiles());
        $this->assertSame(0, $expense->files()->count());
    }

    public function test_merge_moves_expenses_and_due_dates_and_drops_the_duplicated_due_date(): void
    {
        [$target, $a, $b] = [$this->category('Alvo'), $this->category('A'), $this->category('B')];
        $this->expense(['categoria_despesa_id' => $a]);
        $this->expense(['categoria_despesa_id' => $b]);
        DB::table('despesa_vencimento')->insert([
            ['fornecedor_id' => 1, 'categoria_despesa_id' => $target, 'dia_vencimento' => 5],
            ['fornecedor_id' => 1, 'categoria_despesa_id' => $a, 'dia_vencimento' => 6],
            ['fornecedor_id' => 2, 'categoria_despesa_id' => $b, 'dia_vencimento' => 7],
        ]);

        app(MergeExpenseCategories::class)([$a, $b, $target], $target);

        $this->assertSame([$target], CategoriaDespesa::pluck('categoria_despesa_id')->all());
        $this->assertSame(2, Despesa::where('categoria_despesa_id', $target)->count());
        $this->assertEqualsCanonicalizing([5, 7], DB::table('despesa_vencimento')->pluck('dia_vencimento')->all());
        $this->assertSame(0, DB::table('despesa_vencimento')->where('categoria_despesa_id', '!=', $target)->count());
    }

    public function test_merging_suppliers_moves_expenses_and_due_dates_and_drops_the_duplicated_due_date(): void
    {
        DB::table('fornecedor')->insert([['fornecedor_id' => 1, 'nome' => 'Alvo'], ['fornecedor_id' => 2, 'nome' => 'A'], ['fornecedor_id' => 3, 'nome' => 'B']]);
        $this->expense(['fornecedor_id' => 2]);
        $this->expense(['fornecedor_id' => 3]);
        DB::table('despesa_vencimento')->insert([
            ['fornecedor_id' => 1, 'categoria_despesa_id' => 10, 'dia_vencimento' => 5],
            ['fornecedor_id' => 2, 'categoria_despesa_id' => 10, 'dia_vencimento' => 6],
            ['fornecedor_id' => 3, 'categoria_despesa_id' => 11, 'dia_vencimento' => 7],
        ]);

        app(MergeSuppliers::class)([2, 3, 1], 1);

        $this->assertSame([1], DB::table('fornecedor')->pluck('fornecedor_id')->all());
        $this->assertSame(2, Despesa::where('fornecedor_id', 1)->count());
        $this->assertEqualsCanonicalizing([5, 7], DB::table('despesa_vencimento')->pluck('dia_vencimento')->all());
        $this->assertSame(0, DB::table('despesa_vencimento')->where('fornecedor_id', '!=', 1)->count());
    }

    public function test_merging_suppliers_rejects_unknown_target_and_empty_sources(): void
    {
        DB::table('fornecedor')->insert(['fornecedor_id' => 1, 'nome' => 'Único']);

        try {
            app(MergeSuppliers::class)([1], 1);
            $this->fail('aceitou origem vazia');
        } catch (DomainException $e) {
            $this->assertSame('Selecione ao menos um fornecedor de origem diferente do destino.', $e->getMessage());
        }

        $this->expectExceptionMessage('Fornecedor destino não encontrado.');
        app(MergeSuppliers::class)([1], 999);
    }

    public function test_merge_rejects_missing_target_and_empty_sources(): void
    {
        $category = $this->category('Única');

        $this->expectException(DomainException::class);
        app(MergeExpenseCategories::class)([$category], $category);
    }

    public function test_merge_rejects_unknown_target(): void
    {
        $category = $this->category('Única');

        $this->expectExceptionMessage('Categoria destino não encontrada.');
        app(MergeExpenseCategories::class)([$category], 999);
    }

    private function category(string $name): int
    {
        return DB::table('categoria_despesa')->insertGetId(['nome' => $name]);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return ['fornecedor_id' => 1, 'centro_custo_id' => 1, 'categoria_despesa_id' => 1, 'valor' => 10, 'data_prevista' => '2026-11-10', 'tipo_despesa' => 1];
    }

    /** @param  array<string, mixed>  $attributes */
    private function expense(array $attributes = []): Despesa
    {
        return Despesa::create($attributes + $this->data() + ['status' => Despesa::STATUS_OPEN, 'created_by' => 1, 'created_at' => now()]);
    }
}
