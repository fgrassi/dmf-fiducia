<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Documents\BillingInstructionPdf;
use App\Actions\Booking\Notices\ImportDocumentsNotice;
use App\Actions\CotacaoImpo\QuotationPdf;
use App\Models\EmbEmbarqueFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ImportDocumentsNoticeTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 10:00:00');
        Storage::fake('tracking_uploads');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente <A>'], ['pessoa_id' => 2, 'nome' => 'Exportador X'], ['pessoa_id' => 3, 'nome' => 'Importador Y']]);
        $this->fakePdfs();
    }

    public function test_sends_the_documents_of_a_new_import_once_and_marks_the_day_it_went_out(): void
    {
        $this->booking(1, 'BKG1', ['cotacao_impo_id' => 1, 'invoice' => 'INV1', 'pessoa_id_cliente' => 2, 'pessoa_id_importador' => 3]);
        $this->purchaseFreight(1, 1, 'frete.pdf');
        $this->purchaseFreight(1, 2, 'sem-arquivo.pdf', onDisk: false);
        DB::table('cotacao_impo')->insert($this->quotationRow());

        $this->assertSame(1, app(ImportDocumentsNotice::class)->send());

        $this->assertSame(['[DOCUMENTOS] Novo Embarque - BKG1 // Cnee: Importador Y'], $this->sentSubjects()->all());
        $this->assertSame(['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<th style="white-space: nowrap" align="left">Cliente:</th><td>Cliente &lt;A&gt;</td>', $this->sentHtml());
        $this->assertStringContainsString('<th style="white-space: nowrap" align="left">Shipper:</th><td>Exportador X</td>', $this->sentHtml());
        $this->assertStringContainsString('/images/email/head_pront.png', $this->sentHtml());
        $attachments = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $attachments);
        $this->assertSame(['frete.pdf', 'cotacao_importacao_BKG1_.pdf', 'billing_instruction_BKG1_.pdf'], array_map(fn ($part) => $part->getPreparedHeaders()->getHeaderParameter('Content-Disposition', 'filename'), $attachments->getAttachments()));
        $this->assertSame('2026-11-09', substr((string) DB::table('embarque')->where('embarque_id', 1)->value('envio_documentos_impo'), 0, 10));

        $this->assertSame(0, app(ImportDocumentsNotice::class)->send());
        $this->assertCount(1, $this->sentSubjects());
    }

    public function test_skips_bookings_without_the_freight_file_already_sent_old_or_not_imports(): void
    {
        $this->booking(1, 'NO-FILE');
        $this->booking(2, 'SENT', ['envio_documentos_impo' => '2026-11-01']);
        $this->booking(3, 'OLD', ['dteCadastro' => '2016-07-14']);
        $this->booking(4, 'EXPORT', ['impor_expor' => 'e']);
        $this->booking(5, 'OTHER-TYPE');
        foreach ([2, 3, 4] as $id) {
            $this->purchaseFreight($id, $id, "f{$id}.pdf");
        }
        DB::table('emb_embarque_files')->insert(['ref_embarque' => 5, 'ref_file' => 9, 'ref_file_type' => 3]);

        $this->assertSame(0, app(ImportDocumentsNotice::class)->send());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    public function test_a_booking_that_fails_to_render_stays_pending_without_blocking_the_next_one(): void
    {
        $this->booking(1, 'BROKEN');
        $this->booking(2, 'FINE');
        $this->purchaseFreight(1, 1, 'a.pdf');
        $this->purchaseFreight(2, 2, 'b.pdf');
        $this->mock(BillingInstructionPdf::class, function ($mock) {
            $mock->shouldReceive('render')->once()->andThrow(new RuntimeException('sem dados'));
            $mock->shouldReceive('render')->once()->andReturn($this->tcpdf('billing'));
        });

        $this->assertSame(1, app(ImportDocumentsNotice::class)->send());
        $this->assertSame(['[DOCUMENTOS] Novo Embarque - FINE // Cnee: '], $this->sentSubjects()->all());
        $this->assertNull(DB::table('embarque')->where('embarque_id', 1)->value('envio_documentos_impo'));
        $this->assertNotNull(DB::table('embarque')->where('embarque_id', 2)->value('envio_documentos_impo'));
    }

    private function fakePdfs(): void
    {
        $this->mock(BillingInstructionPdf::class, fn ($mock) => $mock->shouldReceive('render')->andReturn($this->tcpdf('billing')));
        $this->mock(QuotationPdf::class, fn ($mock) => $mock->shouldReceive('render')->andReturn($this->tcpdf('quotation')));
    }

    private function tcpdf(string $content): \TCPDF
    {
        return Mockery::mock(\TCPDF::class, fn ($pdf) => $pdf->shouldReceive('Output')->with('', 'S')->andReturn("%PDF {$content}"));
    }

    private function purchaseFreight(int $bookingId, int $fileId, string $name, bool $onDisk = true): void
    {
        DB::table('cmn_files')->insert(['id' => $fileId, 'name' => $name, 'created_at' => '2026-11-01', 'status' => 's']);
        DB::table('emb_embarque_files')->insert(['ref_embarque' => $bookingId, 'ref_file' => $fileId, 'ref_file_type' => EmbEmbarqueFile::PURCHASE_FREIGHT]);
        $onDisk && Storage::disk('tracking_uploads')->put("docs_emb/{$name}", '%PDF freight');
    }

    /** @return array<string, mixed> */
    private function quotationRow(): array
    {
        return ['cotacao_impo_id' => 1, 'pessoa_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 1, 'transit_time' => 30, 'free_time' => 7, 'armador_id' => 1, 'incoterm_id' => 1, 'validade_max' => '2026-12-31', 'referencia' => 'COT-1'];
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'dteCadastro' => '2026-10-01',
        ], ...$attributes]);
    }
}
