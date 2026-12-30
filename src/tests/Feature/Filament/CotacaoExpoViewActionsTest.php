<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CotacoesExpo\CotacaoExpoResource;
use App\Filament\Resources\CotacoesExpo\Pages\ViewCotacaoExpo;
use App\Models\CotacaoExpo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\ExportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoExpoViewActionsTest extends TestCase
{
    use ExportQuotationFixture, LegacySchema;

    private CotacaoExpo $record;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'export']));
        $this->actingAs($this->user);
        $this->record = $this->quotation(['created_by' => $this->user->getKey()]);
    }

    public function test_duplicates_the_own_quotation_straight_away_and_opens_the_copy(): void
    {
        $page = $this->page()
            ->callAction('duplicar')
            ->assertNotified('Registro duplicado com sucesso!');

        $copy = CotacaoExpo::where('cotacao_expo_id', '<>', $this->record->getKey())->sole();
        $page->assertRedirect(CotacaoExpoResource::getUrl('view', ['record' => $copy]));
        $this->assertSame($this->user->getKey(), (int) $copy->created_by);
    }

    public function test_deletes_after_confirming_and_goes_back_to_the_list(): void
    {
        $this->page()
            ->callAction('excluir')
            ->assertNotified('Registro excluído com sucesso!')
            ->assertRedirect(CotacaoExpoResource::getUrl('index'));

        $this->assertDatabaseMissing('cotacao_expo', ['cotacao_expo_id' => $this->record->getKey()]);
    }

    public function test_a_quotation_with_a_booking_shows_the_refusal_and_stays(): void
    {
        DB::table('embarque')->insert(['cotacao_expo_id' => $this->record->getKey()]);

        $this->page()
            ->callAction('excluir')
            ->assertNotified('A cotação está ligada a uma reserva e não pode ser excluída!')
            ->assertNoRedirect();

        $this->assertDatabaseHas('cotacao_expo', ['cotacao_expo_id' => $this->record->getKey()]);
    }

    public function test_finishes_with_a_justification_and_the_action_goes_away(): void
    {
        $this->page()
            ->assertActionVisible('finalizar')
            ->callAction('finalizar', ['texto' => 'Sem retorno'])
            ->assertHasNoActionErrors()
            ->assertNotified('Cotação finalizada com sucesso.')
            ->assertActionHidden('finalizar');

        $this->assertSame(CotacaoExpo::FINISHED, $this->record->fresh()->status);
        $this->assertStringContainsString('finalizada: Sem retorno', DB::table('cmn_client_fup')->value('descr'));
    }

    public function test_downloads_the_proposal_and_the_mirror(): void
    {
        $this->page()
            ->callAction('gerarPdf')
            ->assertFileDownloaded();
        $this->page()
            ->callAction('espelho')
            ->assertFileDownloaded();
    }

    private function page(?CotacaoExpo $record = null): Testable
    {
        return Livewire::test(ViewCotacaoExpo::class, ['record' => ($record ?? $this->record)->getKey()]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function quotation(array $attributes = []): CotacaoExpo
    {
        return CotacaoExpo::find(DB::table('cotacao_expo')->insertGetId($attributes + [
            'pessoa_id' => $this->client, 'vendedor_id' => $this->seller, 'armador_id' => $this->carrier, 'produto_id' => $this->product,
            'porto_origem_id' => $this->origin, 'porto_destino_id' => $this->destination, 'transit_time' => 30, 'transbordo' => 'DIRETO',
            'frequencia' => 'Semanal', 'validade' => '2026-12-31', 'status' => CotacaoExpo::CREATED, 'created_at' => '2026-11-01 10:00:00',
        ]));
    }
}
