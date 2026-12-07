<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\ImoNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\SentMessage;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ImoNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        Storage::fake('tracking_uploads');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente <A>'], ['pessoa_id' => 2, 'nome' => 'Exportador']]);
        DB::table('armador')->insert([['armador_id' => 1, 'nome' => 'MAERSK', 'instrucao_imo' => "Linha 1\nLinha 2"], ['armador_id' => 2, 'nome' => 'MSC', 'instrucao_imo' => '']]);
        DB::table('armador_arquivo_carga_perigosa')->insert([['armador_id' => 1, 'nome_arquivo' => 'imo.pdf'], ['armador_id' => 1, 'nome_arquivo' => 'sumiu.pdf']]);
        Storage::disk('tracking_uploads')->put('armador/imo/imo.pdf', 'pdf');
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Vendedor', 'email' => 'vendedor@dmflog.com.br', 'receber_avisos' => 's', 'ctr_ferias' => 0]);
    }

    public function test_cargo_warning_goes_to_the_tracking_contacts_with_the_carrier_instruction_and_files(): void
    {
        $this->booking(1, 'IMO', ['chegada_prevista' => '2026-11-24', 'invoice' => 'INV1']);
        DB::table('bl')->insert(['embarque_id' => 1, 'bl' => 'HBL<1>']);
        $this->booking(2, 'FAR', ['chegada_prevista' => '2026-11-25']);
        $this->booking(3, 'MARKED', ['controle_imo' => 's']);
        $this->booking(4, 'NO-FILES', ['armador_id' => 2]);
        $this->booking(5, 'NO-DEPARTURE', [], departed: false);
        $this->booking(6, 'NOT-DANGEROUS', [], dangerous: 0);

        $this->assertSame(1, app(ImoNotices::class)->cargoWarning());
        $this->assertSame(['Aviso - Carga Perigosa: IMO - Cliente <A>'], $this->sentSubjects()->all());
        $this->assertSame(['vendedor@dmflog.com.br'], $this->sentRecipients());
        $this->assertSame(['docimportacao@dmflog.com.br'], $this->sentRecipients('cc'));
        $this->assertStringContainsString('<ul><li>HBL&lt;1&gt;</li></ul>', $this->sentHtml());
        $this->assertStringContainsString('<p>Invoice: INV1</p><p>Shipper: Exportador</p><p>Chegada Prevista: 24/11/2026</p><p>Linha 1<br />', $this->sentHtml());
        $attachments = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getAttachments();
        $this->assertSame(['imo.pdf'], array_map(fn ($part) => $part->getPreparedHeaders()->getHeaderParameter('Content-Disposition', 'filename'), $attachments));
    }

    public function test_cargo_warning_names_the_dufrio_shipper_and_goes_to_the_documents_team_without_contacts(): void
    {
        DB::table('vendedor')->update(['receber_avisos' => 'n']);
        $this->booking(1, 'DUF', ['cliente_id' => 6225, 'invoice' => 'PI1']);
        DB::table('pessoa')->insert(['pessoa_id' => 6225, 'nome' => 'Dufrio']);

        $this->assertSame(1, app(ImoNotices::class)->cargoWarning());
        $this->assertSame(['Aviso - Carga Perigosa: DUF - DUFRIO - Exportador - PI nr.: PI1'], $this->sentSubjects()->all());
        $this->assertSame(['docimportacao@dmflog.com.br'], $this->sentRecipients());
    }

    public function test_carrier_control_lists_bookings_not_sent_and_not_confirmed(): void
    {
        $this->booking(1, 'NO-ROW', ['controle_imo' => 's']);
        $this->booking(2, 'NOT-SENT', ['controle_imo' => 's']);
        DB::table('controle_imo_ci')->insert(['embarque_id' => 2]);
        $this->booking(3, 'NOT-CONFIRMED', ['controle_imo' => 's']);
        DB::table('controle_imo_ci')->insert(['embarque_id' => 3, 'envio_imo_armador' => '2026-11-01']);
        $this->booking(4, 'DONE', ['controle_imo' => 's']);
        DB::table('controle_imo_ci')->insert(['embarque_id' => 4, 'envio_imo_armador' => '2026-11-01', 'confirmacao_imo_armador' => '2026-11-02']);
        $this->booking(5, 'FINISHED', ['controle_imo' => 's', 'finalizado' => 'e']);
        $this->booking(6, 'UNMARKED');

        $this->assertSame(3, app(ImoNotices::class)->carrierControl());
        $this->assertSame(['[Aviso] Controle Documentação IMO Armador'], $this->sentSubjects()->all());
        $this->assertStringContainsString('NÃO enviados ao armador.<ul><li>NO-ROW - MAERSK</li><li>NOT-SENT - MAERSK</li></ul>', $this->sentHtml());
        $this->assertStringContainsString('armador.<ul><li>NOT-CONFIRMED - MAERSK</li></ul>', $this->sentHtml());
    }

    public function test_carrier_control_shows_a_placeholder_when_one_of_the_lists_is_empty(): void
    {
        $this->booking(1, 'NOT-CONFIRMED', ['controle_imo' => 's']);
        DB::table('controle_imo_ci')->insert(['embarque_id' => 1, 'envio_imo_armador' => '2026-11-01']);

        $this->assertSame(1, app(ImoNotices::class)->carrierControl());
        $this->assertStringContainsString('<ul><li><i>Nenhuma Reserva</i></li></ul>', $this->sentHtml());
    }

    public function test_carrier_without_instructions_lists_todays_dangerous_bookings_of_carriers_missing_the_instruction_or_files(): void
    {
        $this->booking(1, 'NO-INSTRUCTION', ['armador_id' => 2, 'dteCadastro' => '2026-11-09']);
        DB::table('armador_arquivo_carga_perigosa')->insert(['armador_id' => 2, 'nome_arquivo' => 'x.pdf']);
        $this->booking(2, 'COMPLETE', ['dteCadastro' => '2026-11-09']);
        $this->booking(3, 'YESTERDAY', ['armador_id' => 2, 'dteCadastro' => '2026-11-08']);
        DB::table('armador')->insert(['armador_id' => 3, 'nome' => 'SEM-ARQUIVOS', 'instrucao_imo' => 'tem texto']);
        $this->booking(4, 'NO-FILES', ['armador_id' => 3, 'dteCadastro' => '2026-11-09']);

        $this->assertSame(2, app(ImoNotices::class)->carrierWithoutInstructions());
        $this->assertSame(['chamado@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<li>NO-INSTRUCTION - MSC</li><li>NO-FILES - SEM-ARQUIVOS</li>', $this->sentHtml());
        $this->assertStringNotContainsString('COMPLETE', $this->sentHtml());
        $this->assertStringNotContainsString('YESTERDAY', $this->sentHtml());
    }

    public function test_carriers_without_files_lists_their_open_imo_bookings(): void
    {
        $this->booking(1, 'B2', ['armador_id' => 2, 'chegada_prevista' => '2026-12-02', 'navio_id' => 1]);
        $this->booking(2, 'B1', ['armador_id' => 2, 'chegada_prevista' => '2026-12-01']);
        $this->booking(3, 'HAS-FILES');
        $this->booking(4, 'MARKED', ['armador_id' => 2, 'controle_imo' => 's']);
        $this->booking(5, 'FINISHED', ['armador_id' => 2, 'finalizado' => 'e']);
        DB::table('navio')->insert(['navio_id' => 1, 'nome' => 'Navio Um']);

        $this->assertSame(1, app(ImoNotices::class)->carriersWithoutFiles());
        $this->assertSame(['docimportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<ul><li>MSC<ul><li>B1<ul><li>ETA: 01/12/2026</li><li>Cliente: Cliente &lt;A&gt;</li><li>Destino: </li><li>Navio: </li></ul></li><li>B2<ul><li>ETA: 02/12/2026</li>', $this->sentHtml());
        $this->assertStringContainsString('<li>Navio: Navio Um</li>', $this->sentHtml());
        foreach (['HAS-FILES', 'MARKED', 'FINISHED'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $this->sentHtml());
        }
    }

    public function test_sends_nothing_when_there_is_nothing_to_list(): void
    {
        $this->assertSame(0, app(ImoNotices::class)->cargoWarning());
        $this->assertSame(0, app(ImoNotices::class)->carrierControl());
        $this->assertSame(0, app(ImoNotices::class)->carrierWithoutInstructions());
        $this->assertSame(0, app(ImoNotices::class)->carriersWithoutFiles());
        $this->assertSame(0, Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn (SentMessage $m) => 1)->sum());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = [], bool $departed = true, int $dangerous = 1): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'pessoa_id_cliente' => 2, 'vendedor_id' => 1, 'armador_id' => 1, 'impor_expor' => 'i',
            'tipo_embarque' => 'm', 'finalizado' => 'n', 'controle_imo' => '', 'chegada_prevista' => '2026-11-20', 'dteCadastro' => '2026-11-01',
        ], ...$attributes]);
        DB::table('mercadoria')->insert(['embarque_id' => $id, 'carga_perigosa' => $dangerous]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
    }
}
