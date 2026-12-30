<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CotacoesSeguro\CotacaoSeguroResource;
use App\Filament\Resources\CotacoesSeguro\Pages\CreateCotacaoSeguro;
use App\Filament\Resources\CotacoesSeguro\Pages\EditCotacaoSeguro;
use App\Filament\Resources\CotacoesSeguro\Pages\ListCotacoesSeguro;
use App\Models\CotacaoSeguro;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoSeguroResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente', 'ctr_blacklist' => 0], ['pessoa_id' => 2, 'nome' => 'Bloqueado', 'ctr_blacklist' => 1]]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Shanghai'], ['porto_id' => 2, 'nome' => 'Rio Grande']]);
        DB::table('cmn_currencies')->insert(['id' => 1, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Bia']);
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import'])));
    }

    public function test_the_calculator_fills_the_values_and_the_quotation_is_created(): void
    {
        $page = Livewire::test(CreateCotacaoSeguro::class)
            ->fillForm($this->filled())
            ->callAction(TestAction::make('calculadora')->schemaComponent('valores', schema: 'form'), ['fob' => 10000, 'frete' => 2000])
            ->assertSchemaStateSet(['despesas' => '1200', 'cobertura' => null, 'cobertura_despesa' => '41,88', 'custo_seguro' => '11,88'])
            ->call('create')
            ->assertHasNoFormErrors();

        $quotation = CotacaoSeguro::sole();
        $page->assertRedirect(CotacaoSeguroResource::getUrl('edit', ['record' => $quotation]));
        $this->assertSame([10000.0, 2000.0, 41.88, 11.88], [$quotation->valor_fob, $quotation->valor_frete, $quotation->cobertura_despesa, $quotation->custo_seguro]);
        $this->assertStringStartsWith('SEGAS', $quotation->referencia);
    }

    public function test_a_blacklisted_client_is_refused(): void
    {
        Livewire::test(CreateCotacaoSeguro::class)
            ->fillForm($this->filled(['pessoa_id' => 2]))
            ->call('create')
            ->assertNotified('O cliente selecionado está na blacklist do sistema!');

        $this->assertDatabaseCount('cotacao_seguro', 0);
    }

    public function test_the_edit_page_downloads_the_pdf_and_duplicates(): void
    {
        $quotation = CotacaoSeguro::create(['referencia' => 'SEGAS1-26', ...$this->filled(['cobertura' => 40.8])]);

        Livewire::test(EditCotacaoSeguro::class, ['record' => $quotation->getKey()])
            ->callAction('gerarPdf')
            ->assertFileDownloaded();

        $page = Livewire::test(EditCotacaoSeguro::class, ['record' => $quotation->getKey()])
            ->callAction('duplicar')
            ->assertNotified('Registro duplicado com sucesso!');

        $copy = CotacaoSeguro::query()->whereKeyNot($quotation->getKey())->sole();
        $page->assertRedirect(CotacaoSeguroResource::getUrl('edit', ['record' => $copy]));
        $this->assertSame(40.8, $copy->cobertura);
    }

    public function test_the_list_shows_today_by_day_and_needs_import_or_manager(): void
    {
        $today = CotacaoSeguro::create(['referencia' => 'SEGAS1-26', 'created_at' => now()->setTime(15, 0), ...$this->filled()]);
        $old = CotacaoSeguro::create(['referencia' => 'SEGAS2-26', 'created_at' => now()->subMonths(2), ...$this->filled()]);

        Livewire::test(ListCotacoesSeguro::class)
            ->filterTable('exibir', 'hoje')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$old]);

        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Caio', 'login' => 'caio', 'senha' => 'x', 'status' => 1, 'credentials' => 'export'])));
        $this->assertFalse(CotacaoSeguroResource::canAccess());
    }

    /** @return array<string, mixed> */
    private function filled(array $overrides = []): array
    {
        return [
            'vendedor_id' => 1, 'pessoa_id' => 1, 'garantia' => 'a', 'tipo_transporte' => 'm', 'porto_origem_id' => 1, 'porto_destino_id' => 2,
            'moeda_id' => 1, 'valor_fob' => 1, 'valor_frete' => 1, 'despesas' => 1, ...$overrides,
        ];
    }
}
