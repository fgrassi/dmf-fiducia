<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Bls\Pages\CreateBl;
use App\Filament\Resources\Bls\Pages\EditBl;
use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Filament\Resources\Embarques\RelationManagers\BlsRelationManager;
use App\Models\Bl;
use App\Models\Embarque;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingBlsTabTest extends TestCase
{
    use LegacySchema;

    public function test_container_rules_follow_the_legacy_screen(): void
    {
        $this->actingAs($this->user());
        DB::table('tipo_container')->insert([['tipo_container_id' => 1, 'nome' => "40' HC"], ['tipo_container_id' => 8, 'nome' => "40' RF"]]);
        $booking = $this->booking();
        $container = ['tipo_container_id' => 1, 'numero' => 'ABCD1234567', 'tara' => '3.800', 'seals_n1' => 'S1', 'qty_pkgs' => '10', 'gross_weight' => '1000,5', 'net_weight' => '900', 'volume' => '30,5'];
        $add = fn (array $row) => $this->create($booking)->fillForm(['bl' => 'HBL-1'])->set('data.container_entry', $row)->call('addContainer');

        $add([...$container, 'volume' => '1.234,5'])->assertHasErrors(['data.container_entry.volume']);
        $add([...$container, 'gross_weight' => 'abc'])->assertHasErrors(['data.container_entry.gross_weight']);
        $add([...$container, 'net_weight' => '0'])->assertHasErrors(['data.container_entry.net_weight']);
        $add([...$container, 'seals_n1' => ''])->assertHasErrors(['data.container_entry.seals_n1']);
        $add([...$container, 'tipo_container_id' => 8])->assertHasErrors(['data.container_entry.temperatura']);
        $this->create($booking)->set('data.container_entry', $container)->call('addContainer')->assertHasErrors(['data.bl']);

        $add($container)->assertHasNoErrors()->assertSet('data.container_entry', []);
        $add([...$container, 'tipo_container_id' => 8, 'temperatura' => -18])->assertHasNoErrors();
    }

    public function test_containers_are_added_edited_copied_and_removed_from_the_list(): void
    {
        $this->actingAs($this->user());
        $page = $this->create($this->booking())->fillForm(['bl' => 'HBL-1']);
        $row = ['tipo_container_id' => 1, 'numero' => 'ABCD1234567', 'tara' => '3.800', 'seals_n1' => 'S1', 'qty_pkgs' => '10', 'gross_weight' => '1000,5', 'net_weight' => '900', 'volume' => '30,25'];

        $page->set('data.container_entry', $row)->call('addContainer');
        $key = array_key_first($page->get('data.containers'));

        $page->call('copyContainer', $key)
            ->assertSet('data.container_entry', ['tipo_container_id' => 1, 'qty_pkgs' => '10', 'gross_weight' => '1000,5', 'net_weight' => '900', 'volume' => '30,25'])
            ->assertSet('data.container_editing', null)
            ->call('cancelContainerEdit')
            ->assertSet('data.container_entry', []);

        $page->call('editContainer', $key)
            ->assertSet('data.container_editing', $key)
            ->set('data.container_entry.numero', 'ZZZZ7654321')
            ->call('addContainer')
            ->assertSet('data.container_editing', null);
        $this->assertSame(['ZZZZ7654321'], collect($page->get('data.containers'))->pluck('numero')->all());

        $page->call('removeContainer', $key)->assertSet('data.containers', [])->assertSet('data.gross_weight', '0,000');
    }

    public function test_the_edit_page_lists_the_saved_containers_and_saves_changes_to_them(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking();
        $bl = Bl::create(['embarque_id' => $booking->getKey(), 'bl' => 'HBL-1', 'status' => 'aberto', 'freight_at' => 'ORIGIN', 'shipper' => "ACME\nCNPJ: 11.222.333/0001-81"]);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => "40' HC"]);
        DB::table('container')->insert(['bl_id' => $bl->getKey(), 'tipo_container_id' => 1, 'numero' => 'ABCD1234567', 'tara' => '3', 'seals_n1' => 'S1', 'seals_n2' => 'S2', 'qty_pkgs' => '1', 'gross_weight' => '10', 'net_weight' => '9', 'volume' => '1']);
        $id = DB::table('container')->value('container_id');

        $page = $this->edit($booking, $bl->getKey())
            ->assertSee("40' HC")
            ->assertSee('ABCD1234567')
            ->assertSee('S1 | S2');

        $key = array_key_first($page->get('data.containers'));
        $page->call('editContainer', $key)
            ->set('data.container_entry.tara', '4')
            ->call('addContainer')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([[$id, '4']], DB::table('container')->get(['container_id', 'tara'])->map(fn ($c) => [(int) $c->container_id, $c->tara])->all());
    }

    public function test_keep_values_leaves_type_quantity_weights_and_volume_in_the_entry_row(): void
    {
        $this->actingAs($this->user());
        $row = ['tipo_container_id' => 1, 'numero' => 'ABCD1234567', 'tara' => '3.800', 'seals_n1' => 'S1', 'qty_pkgs' => '10', 'gross_weight' => '1000,5', 'net_weight' => '900', 'volume' => '30,25'];

        $this->create($this->booking())
            ->fillForm(['bl' => 'HBL-1'])
            ->set('data.container_keep', true)
            ->set('data.container_entry', $row)
            ->call('addContainer')
            ->assertSet('data.container_entry', ['tipo_container_id' => 1, 'qty_pkgs' => '10', 'gross_weight' => '1000,5', 'net_weight' => '900', 'volume' => '30,25']);
    }

    public function test_the_saved_party_picker_only_brings_texts_of_the_bookings_own_party(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking(['impor_expor' => 'i', 'pessoa_id_cliente' => 5]);
        $own = DB::table('cmn_dados_bl')->insertGetId(['ref_pessoa' => 5, 'dados' => 'MY SHIPPER']);
        $other = DB::table('cmn_dados_bl')->insertGetId(['ref_pessoa' => 99, 'dados' => 'SOMEONE ELSE']);

        $this->create($booking)
            ->set('data.saved_shipper', $other)
            ->assertSet('data.shipper', null)
            ->set('data.saved_shipper', $own)
            ->assertSet('data.shipper', 'MY SHIPPER');
    }

    public function test_save_and_finalize_approves_the_bl_and_stores_its_pdf(): void
    {
        Storage::fake('tracking_uploads');
        $this->actingAs($this->user());

        $this->create($this->booking())
            ->fillForm(['bl' => 'HBL-1', 'freight_at' => 'ORIGIN', 'confirm_no_document_shipper' => true])
            ->call('createAndFinalize')
            ->assertHasNoFormErrors();

        $this->assertSame('aprovado', DB::table('bl')->value('status'));
        $this->assertSame(1, DB::table('emb_embarque_files')->count());
    }

    public function test_prints_the_original_from_the_page_and_counts_it(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking();
        $bl = Bl::create(['embarque_id' => $booking->getKey(), 'bl' => 'HBL-1', 'status' => 'aberto']);

        $this->edit($booking, $bl->getKey())
            ->callAction('imprimirOriginal', ['marks' => true])
            ->assertFileDownloaded();

        $this->assertSame(1, (int) $bl->fresh()->cntOriginal);
    }

    public function test_imports_the_selected_online_drafts_from_the_tab(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking();
        $draft = DB::table('bl_online')->insertGetId(['embarque_id' => $booking->getKey(), 'draft_id' => 1, 'shipper' => 'ACME', 'consignee_tax_id' => '', 'notify_tax_id' => '', 'shipper_tax_id' => '']);

        $this->tab($booking)
            ->callAction(TestAction::make('draftOnline')->table(), ['ids' => [$draft]])
            ->assertHasNoActionErrors();

        $this->assertSame(['ACME', 'f'], [DB::table('bl')->value('shipper'), DB::table('bl')->value('status_bl_online')]);
    }

    public function test_damages_are_saved_and_the_protest_letter_downloads_on_demand(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking();
        $bl = Bl::create(['embarque_id' => $booking->getKey(), 'bl' => 'HBL-1']);
        $container = DB::table('container')->insertGetId(['bl_id' => $bl->getKey(), 'numero' => 'ABCD1234567']);

        $tab = $this->tab($booking)
            ->callAction(TestAction::make('avarias')->table(), ['damages' => [$container => 'amassado']])
            ->assertHasNoActionErrors();
        $this->assertSame('amassado', DB::table('container')->value('observacao_avaria'));

        $tab->callAction(TestAction::make('avarias')->table(), ['damages' => [$container => 'amassado']], ['pdf' => true])
            ->assertFileDownloaded();
    }

    public function test_the_online_bl_switch_only_shows_for_online_bls_and_the_booking_import_only_for_cancelled_bookings(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking();
        $online = Bl::create(['embarque_id' => $booking->getKey(), 'bl' => 'ON', 'status_bl_online' => 'f']);
        $manual = Bl::create(['embarque_id' => $booking->getKey(), 'bl' => 'MAN']);

        $this->tab($booking)
            ->assertActionVisible(TestAction::make('alternarBlOnline')->table($online->getKey()))
            ->assertActionHidden(TestAction::make('alternarBlOnline')->table($manual->getKey()))
            ->assertActionHidden(TestAction::make('importarDadosReserva')->table($online->getKey()))
            ->callAction(TestAction::make('alternarBlOnline')->table($online->getKey()));
        $this->assertSame('a', $online->fresh()->status_bl_online);

        $cancelled = $this->booking(['finalizado' => 'c', 'booking' => 'CANCELLED-1']);
        $bl = Bl::create(['embarque_id' => $cancelled->getKey(), 'bl' => 'X']);

        $this->tab($cancelled)
            ->assertActionVisible(TestAction::make('importarDadosReserva')->table($bl->getKey()))
            ->callAction(TestAction::make('importarDadosReserva')->table($bl->getKey()));
        $this->assertSame('CANCELLED-1', $bl->fresh()->bl);
    }

    public function test_the_edit_page_imports_a_draft_spreadsheet(): void
    {
        $this->actingAs($this->user());
        $booking = $this->booking();
        $bl = Bl::create(['embarque_id' => $booking->getKey(), 'bl' => 'HBL-1', 'status' => 'aberto']);
        $book = new Spreadsheet;
        $book->getActiveSheet()->setCellValue([1, 3], 'IMPORTED SHIPPER');
        $book->createSheet();
        $path = tempnam(sys_get_temp_dir(), 'draft').'.xlsx';
        (new Xlsx($book))->save($path);

        $this->edit($booking, $bl->getKey())
            ->callAction('importarDraft', ['arquivo' => UploadedFile::fake()->createWithContent('draft.xlsx', file_get_contents($path))])
            ->assertHasNoActionErrors()
            ->assertSet('data.shipper', 'IMPORTED SHIPPER');

        $this->assertSame('IMPORTED SHIPPER', $bl->fresh()->shipper);
    }

    private function create(Embarque $booking): mixed
    {
        return Livewire::test(CreateBl::class, ['parentRecord' => $booking]);
    }

    private function edit(Embarque $booking, int $id): mixed
    {
        return Livewire::test(EditBl::class, ['parentRecord' => $booking, 'record' => $id]);
    }

    private function tab(Embarque $booking): mixed
    {
        return Livewire::test(BlsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class]);
    }

    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId($attributes + ['booking' => 'EXP'.random_int(1000, 9999), 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'cliente_id' => 1, 'pessoa_id_representante' => 55]));
    }

    private function user(): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.random_int(1, 99999), 'senha' => 'x', 'status' => 1, 'credentials' => 'booking']));
    }
}
