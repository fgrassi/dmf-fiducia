<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\ReleaseNotices;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ReleaseNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
    }

    public function test_release_notice_lists_open_import_releases_arriving_within_fourteen_days(): void
    {
        $this->booking(1, 'LATER', ['chegada_prevista' => '2026-11-20']);
        $this->booking(2, 'SOONER', ['chegada_prevista' => '2026-11-10']);
        $this->booking(3, 'TODAY', ['chegada_prevista' => '2026-11-09']);
        $this->booking(4, 'FAR', ['chegada_prevista' => '2026-11-24']);
        $this->booking(5, 'CANCELED', ['finalizado' => 'c']);
        $this->booking(6, 'EXPORT', ['impor_expor' => 'e']);
        $this->booking(7, 'RELEASED');
        foreach ([1, 2, 3, 4, 5, 6] as $id) {
            DB::table('liberacao_embarque')->insert(['embarque_id' => $id, 'status' => 0]);
        }
        DB::table('liberacao_embarque')->insert(['embarque_id' => 7, 'status' => 1]);

        $this->assertSame(2, app(ReleaseNotices::class)->releasePending());
        $this->assertSame(['[Aviso] Pendências de Liberação de Embarque'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<li>SOONER - Chegada prevista para 10/11/2026</li><li>LATER - Chegada prevista para 20/11/2026</li>', $this->sentHtml());
        foreach (['TODAY', 'FAR', 'CANCELED', 'EXPORT', 'RELEASED'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $this->sentHtml());
        }
    }

    public function test_unconfirmed_departures_lists_overdue_maritime_imports_without_confirmation(): void
    {
        $this->booking(1, 'LATE', ['saida_prevista' => '2026-11-01'], departed: false);
        $this->booking(2, 'OLDER', ['saida_prevista' => '2026-10-01'], departed: false);
        $this->booking(3, 'TODAY', ['saida_prevista' => '2026-11-09'], departed: false);
        $this->booking(4, 'FUTURE', ['saida_prevista' => '2026-11-10'], departed: false);
        $this->booking(5, 'CONFIRMED', ['saida_prevista' => '2026-11-01']);
        $this->booking(6, 'AIR', ['saida_prevista' => '2026-11-01', 'tipo_embarque' => 'a'], departed: false);
        $this->booking(7, 'ANCIENT', ['saida_prevista' => '2016-01-01', 'dteCadastro' => '2016-01-01'], departed: false);
        $this->booking(8, 'CLOSED', ['saida_prevista' => '2026-11-01', 'finalizado' => 's'], departed: false);

        $this->assertSame(3, app(ReleaseNotices::class)->unconfirmedDepartures());
        $this->assertSame(['[Aviso] Pendências de confirmação de Embarque'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br', 'docimportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>OLDER</td><td>Cliente &lt;A&gt;</td><td>01/10/2026</td></tr><tr><td>LATE</td>', $this->sentHtml());
        foreach (['FUTURE', 'CONFIRMED', 'AIR', 'ANCIENT', 'CLOSED'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_origin_docs_notice_lists_pending_releases_of_departed_bookings_arriving_within_fourteen_days(): void
    {
        DB::table('pessoa')->insert(['pessoa_id' => 2, 'nome' => 'Agente X']);
        $this->booking(1, 'LATER', ['chegada_prevista' => '2026-11-20', 'pessoa_id_representante' => 2]);
        $this->booking(2, 'SOONER', ['chegada_prevista' => '2026-11-09', 'saida_prevista' => '2026-10-01']);
        $this->booking(3, 'PAST', ['chegada_prevista' => '2026-11-08']);
        $this->booking(4, 'FAR', ['chegada_prevista' => '2026-11-24']);
        $this->booking(5, 'NOT-DEPARTED', [], departed: false);
        $this->booking(6, 'SENT');
        foreach ([1, 2, 3, 4, 5] as $id) {
            DB::table('liberacao_embarque_origem')->insert(['embarque_id' => $id, 'status' => 0]);
        }
        DB::table('liberacao_embarque_origem')->insert(['embarque_id' => 6, 'status' => 1]);

        $this->assertSame(2, app(ReleaseNotices::class)->originDocsPending());
        $this->assertSame(['[Aviso] Pendências liberação HBL original ao exportador'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<th>Cliente</th><th>Embarque</th><th>Agente</th><th>ETD</th><th>ETA</th>', $this->sentHtml());
        $this->assertStringContainsString('<td>SOONER</td><td></td><td>01/10/2026</td><td>09/11/2026</td></tr><tr><td>Cliente &lt;A&gt;</td><td>LATER</td><td>Agente X</td>', $this->sentHtml());
        foreach (['PAST', 'FAR', 'NOT-DEPARTED', 'SENT'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_carrier_confirmations_send_one_mail_per_carrier_group_from_finance(): void
    {
        DB::table('armador')->insert([['armador_id' => 10, 'nome' => 'CMA-CGM'], ['armador_id' => 13, 'nome' => 'MSC'], ['armador_id' => 14, 'nome' => 'ZIM'], ['armador_id' => 15, 'nome' => 'OTHER']]);
        $this->booking(1, 'MSC-10D', ['impor_expor' => 'e', 'armador_id' => 13, 'saida_efetiva' => '2026-10-30']);
        $this->booking(2, 'CMA-10D', ['impor_expor' => 'e', 'armador_id' => 10, 'saida_efetiva' => '2026-10-30']);
        $this->booking(3, 'MSC-9D', ['impor_expor' => 'e', 'armador_id' => 13, 'saida_efetiva' => '2026-10-31']);
        $this->booking(4, 'ZIM-4D', ['impor_expor' => 'e', 'armador_id' => 14, 'saida_efetiva' => '2026-11-05']);
        $this->booking(5, 'ZIM-10D', ['impor_expor' => 'e', 'armador_id' => 14, 'saida_efetiva' => '2026-10-30']);
        $this->booking(6, 'OTHER-4D', ['impor_expor' => 'e', 'armador_id' => 15, 'saida_efetiva' => '2026-11-05']);
        $this->booking(7, 'IMPORT', ['armador_id' => 13, 'saida_efetiva' => '2026-10-30']);
        $this->booking(8, 'CANCELED', ['impor_expor' => 'e', 'armador_id' => 13, 'saida_efetiva' => '2026-10-30', 'finalizado' => 'c']);

        $this->assertSame(3, app(ReleaseNotices::class)->carrierConfirmations());
        $this->assertSame(['[DMF] Exportaçoes confirmados em 30/10/2026: CMA-CGM/MSC', '[DMF] Exportaçoes confirmados em 05/11/2026: ZIM'], $this->sentSubjects()->all());
        $html = $this->sentHtml();
        $this->assertStringContainsString('<td>CMA-10D</td><td>Cliente &lt;A&gt;</td><td>CMA-CGM</td></tr><tr><td>MSC-10D</td>', $html);
        $this->assertStringContainsString('<td>ZIM-4D</td>', $html);
        foreach (['MSC-9D', 'ZIM-10D', 'OTHER-4D', 'IMPORT', 'CANCELED'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $html);
        }
        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $message);
        $this->assertSame('financeiro@dmflog.com.br', $message->getFrom()[0]->getAddress());
        $this->assertSame('DMF Logistics do Brasil', $message->getFrom()[0]->getName());
        $this->assertSame(['financeiro@dmflog.com.br'], $this->sentRecipients());
    }

    public function test_carrier_confirmations_still_send_when_nothing_was_confirmed(): void
    {
        $this->assertSame(0, app(ReleaseNotices::class)->carrierConfirmations());
        $this->assertSame(['[DMF] Exportaçoes confirmados em 30/10/2026: CMA-CGM/MSC', '[DMF] Exportaçoes confirmados em 05/11/2026: ZIM'], $this->sentSubjects()->all());
        $this->assertStringContainsString('<p>Nenhuma reserva confirmada no dia 30/10/2026</p>', $this->sentHtml());
        $this->assertStringContainsString('<p>Nenhuma reserva confirmada no dia 05/11/2026</p>', $this->sentHtml());
    }

    public function test_sends_nothing_when_there_is_nothing_to_list_or_the_notice_is_off(): void
    {
        $this->assertSame(0, app(ReleaseNotices::class)->releasePending());
        $this->assertSame(0, app(ReleaseNotices::class)->unconfirmedDepartures());
        $this->assertSame(0, app(ReleaseNotices::class)->originDocsPending());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    public function test_a_notice_switched_off_on_the_notices_screen_sends_nothing(): void
    {
        $this->booking(1, 'LATE', ['saida_prevista' => '2026-11-01'], departed: false);
        DB::table('notice_settings')->insert(['notice' => Notice::UnconfirmedDepartures->value, 'enabled' => false]);
        DB::table('notice_settings')->insert(['notice' => Notice::CarrierConfirmations->value, 'enabled' => false]);

        $this->assertSame(0, app(ReleaseNotices::class)->unconfirmedDepartures());
        $this->assertSame(0, app(ReleaseNotices::class)->carrierConfirmations());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = [], bool $departed = true): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'dteCadastro' => '2026-01-01', 'chegada_prevista' => '2026-11-20',
        ], ...$attributes]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
    }
}
