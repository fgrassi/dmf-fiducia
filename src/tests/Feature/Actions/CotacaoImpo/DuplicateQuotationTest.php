<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\DuplicateQuotation;
use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use App\Filament\Resources\CotacoesImpo\Pages\ViewCotacaoImpo;
use App\Models\CotacaoImpo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DuplicateQuotationTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));
        DB::table('cotacao_booking')->insert(['sequencia' => 100]);
    }

    public function test_copies_the_header_with_a_new_reference_date_and_author(): void
    {
        $original = $this->original(['referencia' => 'XX1-25', 'created_by' => 999, 'created_at' => '2025-01-01 10:00:00', 'observacao' => 'Prazo', 'validade' => '0000-00-00', 'validade_max' => '0000-00-00']);

        $copy = app(DuplicateQuotation::class)($original, $this->user);

        $this->assertDatabaseHas('cotacao_impo', [
            'cotacao_impo_id' => $copy->getKey(), 'referencia' => 'AS101-26', 'created_by' => $this->user->getKey(),
            'created_at' => '2026-11-18 12:00:00', 'observacao' => 'Prazo', 'validade' => null, 'validade_max' => '2026-11-18', 'pessoa_id' => $this->client,
        ]);
        $this->assertDatabaseHas('cotacao_impo', ['cotacao_impo_id' => $original->getKey(), 'referencia' => 'XX1-25', 'created_by' => 999]);
    }

    public function test_copies_the_expenses_and_equipment_and_brings_the_current_matrix_values(): void
    {
        $original = $this->original();
        $manual = $this->expense('Manual');
        $fromMatrix = $this->expense('THC');
        $this->item($original, $manual, ['valor_compra' => 7, 'oculta' => 1, 'observacao' => 'à mão']);
        $this->item($original, $fromMatrix, ['valor_compra' => 80]);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $original->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 3, 'flag_imo' => 1]);
        $this->carrierMatrix($fromMatrix, ['expense_value' => 100, 'imo_value' => 130, 'billing' => 'c']);

        $copy = app(DuplicateQuotation::class)($original, $this->user);

        $this->assertSame(
            [['despesa_id' => $manual, 'valor_compra' => 7.0, 'oculta' => '1'], ['despesa_id' => $fromMatrix, 'valor_compra' => 130.0, 'oculta' => null]],
            $this->items($copy, 'despesa_id', 'valor_compra', 'oculta'),
        );
        $this->assertDatabaseHas('cotacao_impo_container', ['cotacao_impo_id' => $copy->getKey(), 'quantidade' => 3, 'flag_imo' => 1]);
        $this->assertDatabaseHas('cotacao_impo_item', ['cotacao_impo_id' => $original->getKey(), 'despesa_id' => $fromMatrix, 'valor_compra' => 80]);
    }

    #[TestWith(['2026-01-01 00:00:00', false])]
    #[TestWith([null, true])]
    public function test_drops_only_a_deleted_seller(?string $deletedAt, bool $kept): void
    {
        $seller = DB::table('vendedor')->insertGetId(['nome' => 'Vendedor', 'deleted_at' => $deletedAt]);

        $copy = app(DuplicateQuotation::class)($this->original(['vendedor_id' => $seller]), $this->user);

        $this->assertSame($kept ? $seller : null, $copy->fresh()->vendedor_id);
    }

    public function test_an_old_quotation_gives_the_copy_the_equipment_of_its_expenses_without_changing_itself(): void
    {
        $original = $this->original();
        $this->item($original, $this->expense());

        $copy = app(DuplicateQuotation::class)($original, $this->user);

        $this->assertDatabaseHas('cotacao_impo_container', ['cotacao_impo_id' => $copy->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 1]);
        $this->assertDatabaseMissing('cotacao_impo_container', ['cotacao_impo_id' => $original->getKey()]);
    }

    public function test_the_button_opens_the_copy(): void
    {
        $this->actingAs($this->user);
        $original = $this->original();

        $page = Livewire::test(ViewCotacaoImpo::class, ['record' => $original->getKey()])
            ->callAction('duplicar')
            ->assertNotified('Registro duplicado com sucesso!');

        $page->assertRedirect(CotacaoImpoResource::getUrl('view', ['record' => CotacaoImpo::max('cotacao_impo_id')]));
        $this->assertDatabaseCount('cotacao_impo', 2);
    }

    /** @param  array<string, mixed>  $attributes */
    private function original(array $attributes = []): CotacaoImpo
    {
        $quotation = $this->quotation();
        DB::table('cotacao_impo')->where('cotacao_impo_id', $quotation->getKey())->update($attributes + ['referencia' => 'XX1-25']);

        return $quotation->fresh();
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(CotacaoImpo $quotation, int $expense, array $attributes = []): void
    {
        DB::table('cotacao_impo_item')->insert($attributes + [
            'cotacao_impo_id' => $quotation->getKey(), 'despesa_id' => $expense, 'moeda_compra_id' => self::USD,
            'tipo_container_id' => $this->equipment, 'tipo_cobranca' => 'c',
        ]);
    }
}
