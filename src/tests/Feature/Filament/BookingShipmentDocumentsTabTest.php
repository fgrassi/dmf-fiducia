<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Filament\Resources\Embarques\RelationManagers\ShipmentDocumentsRelationManager;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingShipmentDocumentsTabTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('tracking_uploads');
        DB::table('emb_embarque_files_types')->insert(['id' => 3, 'name' => 'Master BL']);
    }

    public function test_adds_a_document_approves_the_mbl_and_hides_the_pre_advise_on_imports(): void
    {
        $this->actingAs($this->user('booking,import'));
        $booking = $this->booking();

        $tab = Livewire::test(ShipmentDocumentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertTableActionHidden('preAviso')
            ->assertTableActionVisible('enviarBls')
            ->callTableAction('adicionar', data: ['type' => 3, 'file' => UploadedFile::fake()->create('mbl.pdf', 1)])
            ->assertHasNoTableActionErrors();

        $document = EmbEmbarqueFile::sole();

        $tab->assertCanSeeTableRecords([$document])
            ->assertSee('Não Aprovado')
            ->callTableAction('aprovarMbl', $document);

        $this->assertSame('s', $document->file->fresh()->status);
    }

    public function test_payment_receipt_asks_for_the_payer_bank_and_pays_the_carrier_order(): void
    {
        $this->actingAs($this->user('booking'));
        DB::table('emb_embarque_files_types')->insert(['id' => 54, 'name' => 'Comprovante de Pagamento Armador']);
        DB::table('cmn_banks')->insert(['id' => 3, 'name' => 'Itaú', 'bank_number' => '341', 'created_by' => 1]);
        $booking = $this->booking();
        $order = DB::table('fin_payment_orders')->insertGetId(['ref_armador' => 7, 'created_at' => '2026-10-01', 'status' => 0, 'ref_type' => 1, 'ref_embarque' => $booking->getKey()]);
        $data = ['type' => 54, 'file' => UploadedFile::fake()->create('comp.pdf', 1)];

        $tab = fn () => Livewire::test(ShipmentDocumentsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class]);

        $tab()
            ->callTableAction('adicionar', data: $data)
            ->assertHasTableActionErrors(['payer_bank' => 'required']);

        $this->assertDatabaseCount('emb_embarque_files', 0);

        $tab()
            ->callTableAction('adicionar', data: [...$data, 'payer_bank' => 3])
            ->assertHasNoTableActionErrors();

        $paid = DB::table('fin_payment_orders')->find($order);
        $this->assertSame([1, 3], [(int) $paid->status, (int) $paid->ref_banco]);
    }

    public function test_refuses_a_file_type_outside_the_list(): void
    {
        $this->actingAs($this->user('booking'));

        Livewire::test(ShipmentDocumentsRelationManager::class, ['ownerRecord' => $this->booking(), 'pageClass' => ViewEmbarque::class])
            ->callTableAction('adicionar', data: ['type' => 3, 'file' => UploadedFile::fake()->create('shell.php', 1)])
            ->assertHasTableActionErrors(['file']);

        $this->assertDatabaseCount('emb_embarque_files', 0);
    }

    public function test_the_tab_of_a_cancelled_booking_is_only_for_directors_and_finance(): void
    {
        $booking = $this->booking(['finalizado' => 'c']);

        $this->actingAs($this->user('booking'));
        $this->assertFalse(ShipmentDocumentsRelationManager::canViewForRecord($booking, ViewEmbarque::class));

        $this->actingAs($this->user('booking,financial'));
        $this->assertTrue(ShipmentDocumentsRelationManager::canViewForRecord($booking, ViewEmbarque::class));
        $this->assertFalse(ShipmentDocumentsRelationManager::canViewForRecord($this->booking(['tipo_embarque' => 's']), ViewEmbarque::class));
    }

    public function test_the_other_operation_only_reads_the_tab(): void
    {
        $this->actingAs($this->user('booking,export'));

        Livewire::test(ShipmentDocumentsRelationManager::class, ['ownerRecord' => $this->booking(), 'pageClass' => ViewEmbarque::class])
            ->assertTableActionHidden('adicionar')
            ->assertTableActionHidden('enviarBls');
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }

    private function booking(array $columns = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BKG1', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 1, ...$columns]));
    }
}
