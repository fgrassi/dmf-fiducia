<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\ShipmentDocuments\AddShipmentDocument;
use App\Actions\Booking\ShipmentDocuments\SendBlCopies;
use App\Actions\Booking\ShipmentDocuments\SendPreAdvise;
use App\Actions\Booking\ShipmentDocuments\ShipmentDocuments;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ShipmentDocumentsTest extends TestCase
{
    use LegacySchema;

    private User $user;

    /** @var list<Email> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'mail.always_to' => null]);
        Storage::fake('tracking_uploads');
        Event::listen(MessageSent::class, function (MessageSent $event) {
            $this->mails[] = $event->message;
        });
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking,import,export']));
        $this->travelTo('2026-11-30 10:00');
    }

    public function test_sends_the_pre_advise_once_to_the_agent_contacts_with_the_bls(): void
    {
        $booking = $this->booking('e', ['pessoa_id_representante' => 50, 'house_bl' => 'HBL001']);
        DB::table('bl')->insert(['embarque_id' => $booking->getKey(), 'bl' => 'HBL001', 'status' => 0]);
        foreach ([['a@agent.test', 'e', '1'], ['both@agent.test', 'a', '1'], ['imp@agent.test', 'i', '1'], ['no@agent.test', 'e', '0']] as [$email, $operation, $authorized]) {
            DB::table('agente_contato')->insert(['ref_pessoa' => 50, 'email' => $email, 'operacao' => $operation, 'autorizado' => $authorized, 'created_at' => '2026-01-01']);
        }
        $this->add($booking, ShipmentDocuments::HOUSE_BL, 'HBL001.pdf');
        $this->add($booking, ShipmentDocuments::MASTER_BL, 'mbl.pdf');
        $this->add($booking, 14, 'packing.pdf');

        app(SendPreAdvise::class)($booking, $this->user, 'Obs <x>');

        $mail = $this->mails[0];
        $this->assertSame(['preadvise@dmflog.com.br', 'a@agent.test', 'both@agent.test'], $this->to($mail));
        $this->assertSame(['emb_BKG1_HBL001.pdf', 'emb_BKG1_mbl.pdf'], $this->attached($mail));
        $this->assertStringContainsString('Obs &lt;x&gt;', $mail->getHtmlBody());
        $this->assertDatabaseHas('emb_pre_advise', ['ref_embarque' => $booking->getKey(), 'obs' => 'Obs <x>']);
        $this->assertFalse(SendPreAdvise::allows($booking));
    }

    public function test_sends_the_import_bls_for_deconsolidation_only_after_the_mbl_is_approved(): void
    {
        $booking = $this->booking('i', ['despachante_dmf_id' => 9]);
        DB::table('despachante_contato')->insert(['ref_despachante' => 9, 'name' => 'D', 'email' => 'desc@broker.test', 'tipo' => 'd', 'status' => 1]);
        DB::table('despachante_contato')->insert(['ref_despachante' => 9, 'name' => 'O', 'email' => 'outro@broker.test', 'tipo' => 'x', 'status' => 1]);
        $this->add($booking, ShipmentDocuments::HOUSE_BL, 'hbl.pdf');
        $mbl = $this->add($booking, ShipmentDocuments::MASTER_BL, 'mbl.pdf');
        $this->add($booking, 14, 'packing.pdf');
        $this->mails = [];

        try {
            app(SendBlCopies::class)($booking, $this->user);
            $this->fail('O MBL não está aprovado.');
        } catch (DomainException $e) {
            $this->assertSame('Não foi possível enviar. MBL não aprovado.', $e->getMessage());
        }

        DB::table('cmn_files')->where('id', $mbl->ref_file)->update(['status' => 's']);
        app(SendBlCopies::class)($booking, $this->user, 'Segue');

        $this->assertSame(['docimportacao@dmflog.com.br', 'docimp3@dmflog.com.br', 'desc@broker.test'], $this->to($this->mails[0]));
        $this->assertSame(['emb_BKG1_hbl.pdf', 'emb_BKG1_mbl.pdf'], $this->attached($this->mails[0]));
        $this->assertStringStartsWith('[DMF] DESCONSOLIDAÇÃO: BKG1', $this->mails[0]->getSubject());
        $this->assertDatabaseHas('rastreamento', ['ref_embarque' => $booking->getKey(), 'assunto' => 'Enviado: Documentos de Embarque', 'evento' => 'e']);

        $this->expectExceptionMessage('já foram enviados');
        app(SendBlCopies::class)($booking, $this->user);
    }

    public function test_the_export_copies_go_to_the_draft_box_and_the_client_broker(): void
    {
        $broker = DB::table('despachante')->insertGetId(['nome' => 'LINK', 'email' => 'link@broker.test', 'receber_avisos' => 's']);
        $booking = $this->booking('e', ['despachante_id' => $broker]);
        $this->add($booking, ShipmentDocuments::HOUSE_BL, 'hbl.pdf');
        $this->add($booking, ShipmentDocuments::MASTER_BL, 'mbl.pdf');

        app(SendBlCopies::class)($booking, $this->user);

        $this->assertSame(['draft@dmflog.com.br', 'link@broker.test'], $this->to($this->mails[0]));
        $this->assertSame(['emb_BKG1_hbl.pdf'], $this->attached($this->mails[0]));
    }

    public function test_a_new_file_with_a_used_name_never_replaces_the_old_content(): void
    {
        $booking = $this->booking('i');
        $approved = $this->add($booking, ShipmentDocuments::MASTER_BL, 'mbl.pdf');
        $original = Storage::disk('tracking_uploads')->get('docs_emb/emb_BKG1_mbl.pdf');

        $second = app(AddShipmentDocument::class)($booking, 14, UploadedFile::fake()->createWithContent('mbl.pdf', 'trocado'), $this->user);
        // O registro continua dono do nome mesmo sem o arquivo no disco.
        Storage::disk('tracking_uploads')->delete('docs_emb/emb_BKG1_mbl_2.pdf');
        $third = $this->add($booking, 14, 'mbl.pdf');

        $this->assertSame(['emb_BKG1_mbl.pdf', 'emb_BKG1_mbl_2.pdf', 'emb_BKG1_mbl_3.pdf'], [$approved->file->name, $second->file->name, $third->file->name]);
        $this->assertSame($original, Storage::disk('tracking_uploads')->get('docs_emb/emb_BKG1_mbl.pdf'));
    }

    private function booking(string $operation, array $columns = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BKG1', 'impor_expor' => $operation, 'tipo_embarque' => 'm', ...$columns]));
    }

    private function add(Embarque $booking, int $type, string $name): EmbEmbarqueFile
    {
        return app(AddShipmentDocument::class)($booking, $type, UploadedFile::fake()->create($name, 1), $this->user);
    }

    private function to(Email $mail): array
    {
        return array_map(fn ($address) => $address->getAddress(), $mail->getTo());
    }

    private function attached(Email $mail): array
    {
        return array_map(fn ($part) => $part->getFilename(), $mail->getAttachments());
    }
}
