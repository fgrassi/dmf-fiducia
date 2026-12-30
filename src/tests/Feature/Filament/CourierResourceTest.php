<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Couriers\CourierResource;
use App\Filament\Resources\Couriers\Pages\ListCouriers;
use App\Filament\Resources\Couriers\Pages\ViewCourier;
use App\Filament\Resources\Couriers\RelationManagers\BookingsRelationManager;
use App\Filament\Resources\Couriers\RelationManagers\NamesRelationManager;
use App\Models\ControleCourier;
use App\Models\CtrCourierEmbarque;
use App\Models\CtrCourierSemEmbarque;
use App\Models\FinDespesasVariadas;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CourierResourceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tipo_courier')->insert([['nome' => 'DHL'], ['nome' => 'FEDEX']]);
    }

    public function test_forbids_user_without_auxiliares_credential(): void
    {
        $this->actingAs($this->user('financial'))->get(CourierResource::getUrl())->assertForbidden();
        $this->actingAs($this->user('auxiliares'))->get(CourierResource::getUrl())->assertOk();
    }

    public function test_includes_a_courier_and_goes_to_its_page(): void
    {
        $this->actingAs($this->user('auxiliares'));

        $page = Livewire::test(ListCouriers::class)
            ->callAction('incluir', ['numero' => 'AWB-9', 'data_recebimento' => '2026-10-06', 'tipo_courier_id' => 1, 'conta_utilizada' => 'd']);

        $courier = ControleCourier::firstWhere('numero', 'AWB-9');
        $page->assertRedirect(CourierResource::getUrl('view', ['record' => $courier]));
        $this->assertNull($courier->nota);
    }

    public function test_removes_an_unlinked_courier_from_the_list(): void
    {
        $this->actingAs($this->user('auxiliares'));
        $courier = $this->courier();

        Livewire::test(ListCouriers::class)->callAction(TestAction::make('excluir')->table($courier));

        $this->assertSame(0, ControleCourier::count());
    }

    public function test_links_and_removes_bookings_on_the_courier_page(): void
    {
        $this->actingAs($this->user('auxiliares'));
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'house_bl' => 'HBL10']);
        $courier = $this->courier();
        $manager = fn () => Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $courier, 'pageClass' => ViewCourier::class]);

        $manager()->callAction(TestAction::make('incluir')->table(), ['booking_id' => 10, 'observacao' => 'originais']);
        $link = CtrCourierEmbarque::firstWhere('controle_courier_id', $courier->getKey());

        $manager()->assertSee(['BKG10', 'HBL10', 'originais'])
            ->callAction(TestAction::make('remover')->table($link));

        $this->assertSame(0, $courier->bookings()->count());
    }

    public function test_links_and_removes_names_and_keeps_removal_open_after_the_note_is_linked(): void
    {
        $this->actingAs($this->user('auxiliares'));
        $courier = $this->courier();
        $manager = fn () => Livewire::test(NamesRelationManager::class, ['ownerRecord' => $courier->fresh(), 'pageClass' => ViewCourier::class]);

        $manager()->callAction(TestAction::make('incluir')->table(), ['nome' => 'Fulano']);
        $name = CtrCourierSemEmbarque::firstWhere('controle_courier_id', $courier->getKey());
        $courier->update(['status_vinculo_nota' => 's']);

        $manager()->assertActionHidden(TestAction::make('incluir')->table())
            ->callAction(TestAction::make('delete')->table($name));

        $this->assertSame(0, $courier->names()->count());
    }

    public function test_agent_expense_action_shows_only_with_a_booking_and_locks_the_courier_from_the_page(): void
    {
        $this->actingAs($this->user('auxiliares'));
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'house_bl' => 'HBL10', 'pessoa_id_representante' => 5]);
        $courier = $this->courier(['nota' => 'N-5', 'valor' => 80]);

        Livewire::test(ViewCourier::class, ['record' => $courier->getKey()])->assertActionHidden('despesaAgente');

        $courier->bookings()->create(['embarque_id' => 10]);

        Livewire::test(ViewCourier::class, ['record' => $courier->getKey()])
            ->assertActionVisible('despesaAgente')
            ->callAction('despesaAgente')
            ->assertRedirect(CourierResource::getUrl('view', ['record' => $courier]));

        $this->assertSame(['N-5', 40.0, 's'], [FinDespesasVariadas::first()->invoice, FinDespesasVariadas::first()->valor, $courier->fresh()->status_vinculo_nota]);

        Livewire::test(ListCouriers::class)->assertTableActionHidden('despesaAgente', $courier);
    }

    public function test_agent_expense_action_warns_instead_of_creating_when_the_courier_has_no_note(): void
    {
        $this->actingAs($this->user('auxiliares'));
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'pessoa_id_representante' => 5]);
        $courier = $this->courier(['valor' => 80]);
        $courier->bookings()->create(['embarque_id' => 10]);

        Livewire::test(ListCouriers::class)
            ->callAction(TestAction::make('despesaAgente')->table($courier))
            ->assertNotified('Informe a nota do courier antes de lançar a despesa.');

        $this->assertSame([0, null], [FinDespesasVariadas::count(), $courier->fresh()->status_vinculo_nota]);
    }

    public function test_pdf_asks_to_enable_the_agent_expense_then_creates_it_and_downloads(): void
    {
        $this->actingAs($this->user('auxiliares'));
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'pessoa_id_representante' => 5]);
        $courier = $this->courier(['nota' => 'N-5', 'valor' => 80]);
        $courier->bookings()->create(['embarque_id' => 10]);

        Livewire::test(ListCouriers::class)
            ->mountAction(TestAction::make('pdf')->table($courier))
            ->assertActionMounted(TestAction::make('pdf')->table($courier))
            ->callMountedAction()
            ->assertFileDownloaded("courier-{$courier->getKey()}.pdf");

        $this->assertSame([1, 's'], [FinDespesasVariadas::count(), $courier->fresh()->status_vinculo_nota]);
    }

    public function test_pdf_still_downloads_when_the_expense_is_refused_and_warns_why(): void
    {
        $this->actingAs($this->user('auxiliares'));
        DB::table('embarque')->insert(['embarque_id' => 10, 'booking' => 'BKG10', 'pessoa_id_representante' => 5]);
        $courier = $this->courier(['valor' => 80]);
        $courier->bookings()->create(['embarque_id' => 10]);

        Livewire::test(ListCouriers::class)
            ->callAction(TestAction::make('pdf')->table($courier))
            ->assertNotified('Informe a nota do courier antes de lançar a despesa.')
            ->assertFileDownloaded("courier-{$courier->getKey()}.pdf");

        $this->assertSame(0, FinDespesasVariadas::count());
    }

    public function test_uploads_the_courier_file_from_the_page_and_links_it_on_the_page(): void
    {
        Storage::fake('tracking_uploads');
        $this->actingAs($this->user('auxiliares'));
        $courier = $this->courier();

        Livewire::test(ViewCourier::class, ['record' => $courier->getKey()])
            ->callAction('enviarArquivo', ['file' => UploadedFile::fake()->createWithContent('awb.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n")])
            ->assertRedirect(CourierResource::getUrl('view', ['record' => $courier]));

        $name = $courier->fresh()->arquivo;
        $this->assertStringEndsWith('_awb.pdf', $name);
        Storage::disk('tracking_uploads')->assertExists("courrier/{$name}");

        Livewire::test(ViewCourier::class, ['record' => $courier->getKey()])->assertSee($name);
    }

    private function courier(array $attributes = []): ControleCourier
    {
        return ControleCourier::create($attributes + ['numero' => 'N1', 'data_recebimento' => '2026-10-06', 'tipo_courier_id' => 1, 'conta_utilizada' => 'd']);
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
