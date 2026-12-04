<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CotacoesImpo\CotacaoImpoResource;
use App\Filament\Resources\CotacoesImpo\Pages\ListCotacoesImpo;
use App\Filament\Resources\CotacoesImpo\Pages\ViewCotacaoImpo;
use App\Filament\Resources\CotacoesImpo\RelationManagers\ItemsRelationManager;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CotacaoImpoResourceTest extends TestCase
{
    use LegacySchema;

    private int $dry;

    private int $highCube;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.tracking_uploads.url' => 'https://tracking.test/uploads']);
        $this->actingAs($this->user('import'));
        $this->highCube = DB::table('tipo_container')->insertGetId(['nome' => "40' HC", 'tipo_embarque' => 'm']);
        $this->dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
    }

    #[TestWith(['import', true])]
    #[TestWith(['manager', true])]
    #[TestWith(['admin', true])]
    #[TestWith(['export,booking,financial', false])]
    public function test_opens_for_the_import_or_the_manager_credential(string $credentials, bool $allowed): void
    {
        $this->actingAs($this->user($credentials));

        $this->assertSame($allowed, CotacaoImpoResource::canAccess());
    }

    public function test_the_page_is_forbidden_without_the_credential(): void
    {
        $this->actingAs($this->user('booking'));

        $this->get(CotacaoImpoResource::getUrl())->assertForbidden();
    }

    public function test_lists_the_newest_first_and_marks_the_ones_with_a_booking(): void
    {
        $old = $this->quotation();
        $new = $this->quotation();
        $this->item($new, $this->highCube);
        $this->item($new, $this->highCube);
        $this->item($new, $this->dry);
        DB::table('embarque')->insert(['booking' => 'DMF1', 'cotacao_impo_id' => $old->getKey()]);

        Livewire::test(ListCotacoesImpo::class)
            ->assertCanSeeTableRecords([$new, $old], inOrder: true)
            ->assertTableColumnStateSet('equipamentos', ["20' DRY", "40' HC"], $new)
            ->assertTableColumnStateSet('embarques_exists', false, $new)
            ->assertTableColumnStateSet('embarques_exists', true, $old);
    }

    public function test_the_today_filter_finds_what_was_created_during_the_day(): void
    {
        $this->travelTo('2026-11-18 16:00:00');
        $today = $this->quotation(['created_at' => '2026-11-18 14:35:00']);
        $monday = $this->quotation(['created_at' => '2026-11-16 09:00:00']);
        $lastMonth = $this->quotation(['created_at' => '2026-10-31 09:00:00']);

        Livewire::test(ListCotacoesImpo::class)
            ->filterTable('exibir', 'hoje')
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$monday, $lastMonth])
            ->filterTable('exibir', 'semana')
            ->assertCanSeeTableRecords([$today, $monday])
            ->assertCanNotSeeTableRecords([$lastMonth]);
    }

    public function test_filters_by_the_coloader_and_not_by_the_carrier_of_the_same_register(): void
    {
        $coloader = DB::table('armador')->insertGetId(['nome' => 'ECU']);
        $withColoader = $this->quotation(['coloader_id' => $coloader]);
        $withCarrier = $this->quotation(['armador_id' => $coloader]);

        Livewire::test(ListCotacoesImpo::class)
            ->filterTable('coloader_id', $coloader)
            ->assertCanSeeTableRecords([$withColoader])
            ->assertCanNotSeeTableRecords([$withCarrier]);
    }

    public function test_shows_the_quotation_and_leaves_the_blank_legacy_dates_empty(): void
    {
        $quotation = $this->quotation(['referencia' => 'AB123-26', 'validade' => '0000-00-00', 'validade_max' => '2026-12-15', 'peso' => 1.5, 'mostra_somatorio' => 's']);
        DB::table('cotacao_impo_arquivo')->insert(['cotacao_impo_id' => $quotation->getKey(), 'arquivo' => 'cotacao_impo_AB 123.pdf', 'created_at' => '2026-11-02 10:11:12', 'created_by' => 1]);

        $this->assertNull($quotation->validade);

        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->assertSee('AB123-26')
            ->assertSee('15/12/2026')
            ->assertSee('1,5000')
            ->assertDontSee('-0001')
            ->assertSee('02/11/2026 10:11:12')
            ->assertSeeHtml('https://tracking.test/uploads/cotacao_impo/cotacao_impo_AB%20123.pdf');
    }

    public function test_shows_the_carrier_note_and_opens_it_in_a_popup(): void
    {
        $carrier = DB::table('armador')->insertGetId(['nome' => 'MSC', 'obs' => 'Sem reefer']);

        $quotation = $this->quotation(['armador_id' => $carrier]);
        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->mountAction(TestAction::make('verObservacaoArmador')->schemaComponent('armador.nome', 'infolist'))
            ->assertMountedActionModalSee('Observação do Armador: Sem reefer');

        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->assertDontSee('Observação do Armador: Sem reefer')
            ->call('mountDefaultActions')
            ->assertSet('mountedActions.0.name', 'observacaoArmador')
            ->assertMountedActionModalSee(['MSC', 'Observação do Armador: Sem reefer'])
            ->assertActionVisible(TestAction::make('verObservacaoArmador')->schemaComponent('armador.nome', 'infolist'));

        $quiet = DB::table('armador')->insertGetId(['nome' => 'ONE', 'obs' => '']);
        Livewire::test(ViewCotacaoImpo::class, ['record' => $this->quotation(['armador_id' => $quiet])->getKey()])
            ->call('mountDefaultActions')
            ->assertSet('mountedActions', [])
            ->assertActionHidden(TestAction::make('verObservacaoArmador')->schemaComponent('armador.nome', 'infolist'));
    }

    public function test_typed_html_in_the_remarks_stays_as_text(): void
    {
        $quotation = $this->quotation(['observacao' => '<img src="https://externo.test/pixel.png">']);

        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->assertDontSeeHtml('<img src="https://externo.test')
            ->assertSee('<img src="https://externo.test/pixel.png">');
    }

    public function test_uses_the_saved_equipment_of_the_quotation(): void
    {
        $quotation = $this->quotation();
        $this->item($quotation, $this->highCube);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $this->dry, 'quantidade' => 3, 'flag_imo' => 1]);

        $this->assertSame(
            [["20' DRY", 3, true]],
            $quotation->equipamentos()->map(fn ($row) => [$row->equipment->nome, $row->quantidade, $row->flag_imo])->all(),
        );
    }

    public function test_an_old_quotation_takes_the_equipment_from_the_expenses_without_saving_it(): void
    {
        $quotation = $this->quotation();
        $this->item($quotation, $this->highCube);
        $this->item($quotation, $this->highCube);
        $this->item($quotation, $this->dry);
        $this->item($quotation, null);

        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->assertSee("40' HC");

        $this->assertSame(
            [["20' DRY", 1], ["40' HC", 1]],
            $quotation->equipamentos()->map(fn ($row) => [$row->equipment->nome, $row->quantidade])->all(),
        );
        $this->assertDatabaseCount('cotacao_impo_container', 0);
    }

    public function test_lists_only_this_quotations_expenses_by_origin_equipment_and_name(): void
    {
        $quotation = $this->quotation();
        $origin = $this->item($quotation, $this->highCube, 'AAA ORIGEM', ['origem' => '1']);
        $dry = $this->item($quotation, $this->dry, 'ZZZ', ['origem' => '0']);
        $second = $this->item($quotation, $this->highCube, 'THC', ['origem' => '0']);
        $first = $this->item($quotation, $this->highCube, 'ISPS', ['origem' => '0', 'tipo_cobranca' => 'a', 'valor_venda' => 1234.5, 'iof' => 0]);
        $theirs = $this->item($this->quotation(), $this->highCube);

        // o equipamento "40' HC" tem id menor que o "20' DRY": a ordem do legado é pelo id do equipamento.
        Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $quotation, 'pageClass' => ViewCotacaoImpo::class])
            ->assertCanSeeTableRecords([$first, $second, $dry, $origin], inOrder: true)
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertSee('1.234,50')
            ->assertSee('PA');
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.random_int(1000, 999999), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function quotation(array $attributes = []): CotacaoImpo
    {
        return CotacaoImpo::find(DB::table('cotacao_impo')->insertGetId($attributes + [
            'pessoa_id' => DB::table('pessoa')->insertGetId(['nome' => 'Cliente '.random_int(1000, 999999)]),
            'porto_origem_id' => 1,
            'porto_destino_id' => 2,
            'transit_time' => 30,
            'free_time' => 14,
            'armador_id' => 0,
            'incoterm_id' => 1,
            'validade_max' => '2026-12-31',
            'created_at' => '2026-11-01 10:00:00',
        ]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function item(CotacaoImpo $quotation, ?int $equipment, string $expense = 'THC', array $attributes = []): CotacaoImpoItem
    {
        return CotacaoImpoItem::find(DB::table('cotacao_impo_item')->insertGetId($attributes + [
            'cotacao_impo_id' => $quotation->getKey(),
            'despesa_id' => DB::table('fin_expenses')->insertGetId(['name' => $expense, 'ref_currency' => 1, 'ref_unity' => 1]),
            'moeda_compra_id' => 1,
            'tipo_container_id' => $equipment,
            'tipo_cobranca' => 'c',
        ]));
    }
}
