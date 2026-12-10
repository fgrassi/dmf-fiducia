<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\DocumentNotices;
use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DocumentNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 10:00:00');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
        DB::table('armador')->insert(['armador_id' => 5, 'nome' => 'HSUD']);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Itajaí']]);
        DB::table('navio')->insert([['navio_id' => 1, 'nome' => 'Navio Um'], ['navio_id' => 2, 'nome' => 'Navio Dois']]);
    }

    public function test_direct_bl_notice_lists_departed_bookings_without_a_saved_mbl(): void
    {
        $this->booking(1, 'NO-FILE', ['saida_efetiva' => '2026-11-01']);
        $this->booking(2, 'OTHER-FILE', ['saida_efetiva' => '2026-11-05']);
        DB::table('emb_embarque_files')->insert(['ref_embarque' => 2, 'ref_file' => 1, 'ref_file_type' => 24]);
        $this->booking(3, 'WITH-MBL', ['saida_efetiva' => '2026-11-02']);
        DB::table('emb_embarque_files')->insert(['ref_embarque' => 3, 'ref_file' => 2, 'ref_file_type' => 3]);
        $this->booking(4, 'NOT-DIRECT', ['saida_efetiva' => '2026-11-02', 'bl_direto' => 0]);
        $this->booking(5, 'FUTURE', ['saida_efetiva' => '2026-11-10']);
        $this->booking(6, 'ANCIENT', ['saida_efetiva' => '2017-04-30']);
        $this->booking(7, 'NO-DEPARTURE', ['saida_efetiva' => '2026-11-02'], departed: false);

        $this->assertSame(2, app(DocumentNotices::class)->directBlWithoutMbl());
        $this->assertSame(['[Aviso] Embarques com BL Direto sem MBL Salvo'], $this->sentSubjects()->all());
        $this->assertSame(['draft@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>OTHER-FILE</td><td>Cliente &lt;A&gt;</td><td>05/11/2026</td></tr><tr><td>NO-FILE</td>', $this->sentHtml());
        foreach (['WITH-MBL', 'NOT-DIRECT', 'FUTURE', 'ANCIENT', 'NO-DEPARTURE'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_mbl_approval_notice_lists_import_bookings_with_an_unapproved_mbl_not_added_by_the_instruction(): void
    {
        $this->booking(1, 'NEWER', ['impor_expor' => 'i'], departed: false);
        $this->booking(2, 'OLDER', ['impor_expor' => 'i'], departed: false);
        $this->booking(3, 'APPROVED', ['impor_expor' => 'i'], departed: false);
        $this->booking(4, 'INSTRUCTION', ['impor_expor' => 'i'], departed: false);
        $this->booking(5, 'OTHER-FILE-TYPE', ['impor_expor' => 'i'], departed: false);
        $this->booking(6, 'EXPORT', departed: false);
        $this->booking(7, 'TODAY', ['impor_expor' => 'i'], departed: false);
        $this->mbl(1, 1, '2026-11-05');
        $this->mbl(1, 2, '2026-11-06');
        $this->mbl(2, 3, '2026-10-01');
        $this->mbl(3, 4, '2026-10-02', status: 's');
        $this->mbl(4, 5, '2026-10-03', instruction: '1');
        $this->mbl(5, 6, '2026-10-04', type: 4);
        $this->mbl(6, 7, '2026-10-05');
        $this->mbl(7, 8, '2026-11-09 08:00:00');

        $this->assertSame(2, app(DocumentNotices::class)->mblApprovalPending());
        $this->assertSame(['Relação de MBL pendentes de aprovação'], $this->sentSubjects()->all());
        $this->assertSame(['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('/images/email/head_pront.png', $this->sentHtml());
        $this->assertStringContainsString('<td>OLDER</td><td>Cliente &lt;A&gt;</td></tr><tr><td>NEWER</td>', $this->sentHtml());
        foreach (['APPROVED', 'INSTRUCTION', 'OTHER-FILE-TYPE', 'EXPORT', 'TODAY'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_original_bl_reminder_goes_to_the_tracking_contacts_of_imports_arriving_in_fifteen_days(): void
    {
        DB::table('pessoa')->insert(['pessoa_id' => 2, 'nome' => 'Importador']);
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Vendedor', 'email' => 'vendedor@dmflog.com.br', 'receber_avisos' => 's', 'ctr_ferias' => 0]);
        $this->booking(1, 'BKG', ['impor_expor' => 'i', 'chegada_prevista' => '2026-11-24', 'invoice' => 'INV1', 'vendedor_id' => 1, 'pessoa_id_importador' => 2], departed: false);
        $this->booking(2, 'OTHER-DAY', ['impor_expor' => 'i', 'chegada_prevista' => '2026-11-23', 'vendedor_id' => 1], departed: false);
        $this->booking(3, 'NO-CONTACT', ['impor_expor' => 'i', 'chegada_prevista' => '2026-11-24'], departed: false);

        $this->assertSame(1, app(DocumentNotices::class)->originalBlReminder());
        $this->assertSame(['[Lembrete] BL Original: BKG/INV1 - Importador'], $this->sentSubjects()->all());
        $this->assertSame(['vendedor@dmflog.com.br'], $this->sentRecipients());
        $this->assertSame(['confirmacao@dmflog.com.br'], $this->sentRecipients('bcc'));
        $this->assertSame(['docimportacao@dmflog.com.br'], $this->sentRecipients('replyTo'));
        $this->assertStringContainsString('sob nossa referência BKG e sua referência INV1 está prevista para chegar no dia 24/11/2026', $this->sentHtml());
    }

    public function test_draft_deadline_notice_groups_by_port_and_vessel_over_the_next_five_days(): void
    {
        $this->booking(1, 'A', ['deadline_draft_armador' => '2026-11-09 17:00:00', 'porto_origem_id' => 1, 'navio_id' => 1, 'armador_id' => 5]);
        $this->booking(2, 'B', ['deadline_draft_armador' => '2026-11-14 08:30:00', 'porto_origem_id' => 1, 'navio_id' => 2]);
        $this->booking(3, 'C', ['deadline_draft_armador' => '2026-11-11 09:00:00', 'porto_origem_id' => 2, 'navio_id' => 1]);
        $this->booking(4, 'AFTER', ['deadline_draft_armador' => '2026-11-15 09:00:00', 'porto_origem_id' => 1, 'navio_id' => 1]);
        $this->booking(5, 'CANCELED', ['deadline_draft_armador' => '2026-11-09 09:00:00', 'porto_origem_id' => 1, 'navio_id' => 1, 'finalizado' => 'c']);
        $this->booking(6, 'SUSPENDED', ['deadline_draft_armador' => '2026-11-09 09:00:00', 'porto_origem_id' => 1, 'navio_id' => 1, 'finalizado' => 'p']);
        $this->booking(7, 'NO-VESSEL', ['deadline_draft_armador' => '2026-11-09 09:00:00', 'porto_origem_id' => 1]);

        $this->assertSame(3, app(DocumentNotices::class)->draftDeadline());
        $this->assertSame(['[Aviso] Dead Line Draft Armador'], $this->sentSubjects()->all());
        $this->assertSame(['draft@dmflog.com.br', 'exportacao@dmflog.com.br', 'trackingimp@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<h3>Porto: Itajaí</h3><h4>Navio: Navio Um</h4><ul><li>Booking: C - Cliente: Cliente &lt;A&gt; - Armador:  - Dead Line: 11/11/2026 09:00:00</li></ul>', $this->sentHtml());
        $this->assertStringContainsString('<h3>Porto: Santos</h3><h4>Navio: Navio Dois</h4><ul><li>Booking: B - Cliente: Cliente &lt;A&gt; - Armador:  - Dead Line: 14/11/2026 08:30:00</li></ul><h4>Navio: Navio Um</h4><ul><li>Booking: A - Cliente: Cliente &lt;A&gt; - Armador: HSUD - Dead Line: 09/11/2026 17:00:00</li></ul>', $this->sentHtml());
        foreach (['AFTER', 'CANCELED', 'SUSPENDED', 'NO-VESSEL'] as $excluded) {
            $this->assertStringNotContainsString("Booking: {$excluded}", $this->sentHtml());
        }
    }

    public function test_draft_readiness_notice_lists_exports_due_today_with_a_bl_and_without_hbl(): void
    {
        $this->booking(1, 'DUE', ['deadline_draft_armador' => '2026-11-09 18:00:00', 'saida_prevista' => '2026-11-20', 'chegada_prevista' => '2026-12-10', 'armador_id' => 5, 'house_bl' => '']);
        DB::table('bl')->insert(['embarque_id' => 1, 'bl' => 'H1']);
        $this->booking(2, 'HAS-HBL', ['deadline_draft_armador' => '2026-11-09 18:00:00', 'house_bl' => 'HBL']);
        DB::table('bl')->insert(['embarque_id' => 2, 'bl' => 'H2']);
        $this->booking(3, 'NO-BL', ['deadline_draft_armador' => '2026-11-09 18:00:00']);
        $this->booking(4, 'TOMORROW', ['deadline_draft_armador' => '2026-11-10 18:00:00']);
        DB::table('bl')->insert(['embarque_id' => 4, 'bl' => 'H4']);

        $this->assertSame(1, app(DocumentNotices::class)->draftReadiness());
        $this->assertSame(['[Aviso] Prontidão de Draft'], $this->sentSubjects()->all());
        $this->assertStringContainsString('<td>DUE</td><td>Cliente &lt;A&gt;</td><td>HSUD</td><td>09/11/2026 18:00</td><td>20/11/2026</td><td>10/12/2026</td>', $this->sentHtml());
        $this->assertStringContainsString('<th>ETD</th><th>ETA</th>', $this->sentHtml());
    }

    public function test_temperature_letter_notice_looks_to_tomorrow_and_to_monday_on_fridays(): void
    {
        $this->booking(1, 'TOMORROW', ['dead_line_carta_temperatura' => '2026-11-10', 'pessoa_id_cliente' => 1]);
        $this->booking(2, 'MONDAY', ['dead_line_carta_temperatura' => '2026-11-16']);

        $this->assertSame(1, app(DocumentNotices::class)->temperatureLetterDeadline());
        $this->assertSame(['exportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('para o dia 10/11/2026', $this->sentHtml());
        $this->assertStringContainsString('<li>TOMORROW - Cliente &lt;A&gt;</li>', $this->sentHtml());

        $this->travelTo('2026-11-13');

        $this->assertSame(1, app(DocumentNotices::class)->temperatureLetterDeadline());
        $this->assertStringContainsString('<li>MONDAY - </li>', $this->sentHtml());
    }

    public function test_reefer_notice_groups_the_divergent_bookings_by_client(): void
    {
        DB::table('tipo_container')->insert(['tipo_container_id' => 8, 'nome' => '40RH']);
        $this->booking(1, 'DIVERGENT', ['chegada_prevista' => '2026-12-01']);
        DB::table('mercadoria')->insert(['embarque_id' => 1, 'tipo_container_id' => 8, 'temperatura' => '-18']);
        DB::table('bl')->insert(['bl_id' => 1, 'embarque_id' => 1, 'bl' => 'H1']);
        DB::table('container')->insert(['bl_id' => 1, 'tipo_container_id' => 8, 'temperatura' => '-10']);
        $this->booking(2, 'EQUAL');
        DB::table('mercadoria')->insert(['embarque_id' => 2, 'tipo_container_id' => 8, 'temperatura' => '-18']);
        DB::table('bl')->insert(['bl_id' => 2, 'embarque_id' => 2, 'bl' => 'H2']);
        DB::table('container')->insert(['bl_id' => 2, 'tipo_container_id' => 8, 'temperatura' => '-18']);
        $this->booking(3, 'NO-BL');
        DB::table('mercadoria')->insert(['embarque_id' => 3, 'tipo_container_id' => 8, 'temperatura' => '-18']);

        $this->assertSame(1, app(DocumentNotices::class)->reeferTemperatureDivergence());
        $this->assertSame(['[Aviso] Temperatura REEFER divergente'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br', 'draft@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<h3>Cliente &lt;A&gt;</h3>', $this->sentHtml());
        $this->assertStringContainsString('<td>DIVERGENT</td><td>40RH</td><td>-18°</td><td>-10°</td>', $this->sentHtml());
        $this->assertStringNotContainsString('EQUAL', $this->sentHtml());
    }

    /** @param  array<string, mixed>  $attributes */
    private function mbl(int $bookingId, int $fileId, string $createdAt, string $status = 'n', ?string $instruction = null, int $type = 3): void
    {
        DB::table('cmn_files')->insert(['id' => $fileId, 'created_at' => $createdAt, 'status' => $status]);
        DB::table('emb_embarque_files')->insert(['ref_embarque' => $bookingId, 'ref_file' => $fileId, 'ref_file_type' => $type, 'ctr_instr' => $instruction]);
    }

    private function booking(int $id, string $booking, array $attributes = [], bool $departed = true): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'bl_direto' => 1,
        ], ...$attributes]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
    }

    public function test_the_fields_chosen_on_the_email_page_build_the_items_of_the_temperature_letter_list(): void
    {
        $this->booking(1, 'TOMORROW', ['dead_line_carta_temperatura' => '2026-11-10', 'pessoa_id_cliente' => 1, 'armador_id' => 5]);
        app(UpdateNoticeSetting::class)(Notice::TemperatureLetterDeadline, ['columns' => [['field' => 'armador', 'label' => 'ignorado'], ['field' => 'reserva', 'label' => null], ['field' => 'deadline_carta_temperatura', 'label' => null]]]);

        app(DocumentNotices::class)->temperatureLetterDeadline();

        $this->assertStringContainsString('<ul><li>HSUD - TOMORROW - 10/11/2026</li></ul>', $this->sentHtml());
    }
}
