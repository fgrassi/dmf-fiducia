<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\ScheduleNotices;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ScheduleNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
        DB::table('armador')->insert([['armador_id' => 5, 'nome' => 'HSUD'], ['armador_id' => 19, 'nome' => 'HAPAG'], ['armador_id' => 7, 'nome' => 'OUTRO']]);
        DB::table('porto')->insert(['porto_id' => 1, 'nome' => 'Santos']);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => '40HC']);
    }

    public function test_pending_arrival_lists_maritime_imports_without_confirmation_arriving_within_three_days(): void
    {
        $this->booking(1, 'OK', ['chegada_prevista' => '2026-11-12']);
        DB::table('mercadoria')->insert(['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1]);
        $this->booking(2, 'LATE', ['chegada_prevista' => '2026-10-01']);
        $this->booking(3, 'FAR', ['chegada_prevista' => '2026-11-13']);
        $this->booking(4, 'CONFIRMED', ['chegada_prevista' => '2026-11-10']);
        DB::table('arrival_confirmation')->insert(['ref_embarque' => 4, 'created_by' => 1]);
        $this->booking(5, 'OLD', ['chegada_prevista' => '2019-12-31']);
        $this->booking(6, 'CANCELED', ['chegada_prevista' => '2026-11-10', 'finalizado' => 'c']);
        $this->booking(7, 'EXPORT', ['chegada_prevista' => '2026-11-10', 'impor_expor' => 'e']);
        $this->booking(8, 'AIR', ['chegada_prevista' => '2026-11-10', 'tipo_embarque' => 'a']);

        $this->assertSame(2, app(ScheduleNotices::class)->pendingArrival());
        $this->assertSame(['[Aviso] Embarques com ETA próximo'], $this->sentSubjects()->all());
        $this->assertSame(['diego@dmflog.com.br', 'tracking@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>LATE</td>', $this->sentHtml());
        $this->assertStringContainsString('<td>OK</td><td>Cliente &lt;A&gt;</td><td>12/11/2026</td><td><ul><li>2x40HC</li></ul></td>', $this->sentHtml());
        $this->assertSame(1, strpos($this->sentHtml(), 'LATE') < strpos($this->sentHtml(), '>OK<') ? 1 : 0);
        foreach (['FAR', 'CONFIRMED', 'OLD', 'CANCELED', 'EXPORT', 'AIR'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_hsud_maersk_notice_lists_exports_departing_within_ten_days_and_replies_to_it(): void
    {
        $this->booking(1, 'IN', ['impor_expor' => 'e', 'armador_id' => 5, 'saida_prevista' => '2026-11-19', 'controle_confirmacao' => 1, 'porto_destino_id' => 1]);
        $this->booking(2, 'FAR', ['impor_expor' => 'e', 'armador_id' => 5, 'saida_prevista' => '2026-11-20']);
        $this->booking(3, 'OTHER', ['impor_expor' => 'e', 'armador_id' => 7, 'saida_prevista' => '2026-11-10']);
        $this->booking(4, 'IMPORT', ['armador_id' => 5, 'saida_prevista' => '2026-11-10']);
        $this->booking(5, 'PAST', ['impor_expor' => 'e', 'armador_id' => 5, 'saida_prevista' => '2026-11-08']);

        $this->assertSame(1, app(ScheduleNotices::class)->departuresHsudMaersk());
        $this->assertSame(['Relação de Reservas HSUD/MAERSK ETD+10 dias'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertSame(['chamado@dmflog.com.br'], $this->sentRecipients('replyTo'));
        $this->assertStringContainsString('<td>IN</td><td>Cliente &lt;A&gt;</td><td>HSUD</td><td>19/11/2026</td><td>Santos</td><td>SIM</td>', $this->sentHtml());
    }

    public function test_hapag_notice_looks_twenty_days_ahead_and_only_at_hapag(): void
    {
        $this->booking(1, 'HAPAG', ['impor_expor' => 'e', 'armador_id' => 19, 'saida_prevista' => '2026-11-29']);
        $this->booking(2, 'HSUD', ['impor_expor' => 'e', 'armador_id' => 5, 'saida_prevista' => '2026-11-12']);

        $this->assertSame(1, app(ScheduleNotices::class)->departuresHapag());
        $this->assertSame(['Relação de Reservas Hapag Lloyd ETD + 20 dias'], $this->sentSubjects()->all());
        $this->assertStringNotContainsString('HSUD</td>', $this->sentHtml());
    }

    public function test_cargo_ready_notice_looks_two_and_fifteen_days_ahead_at_any_hour(): void
    {
        $this->booking(1, 'TWO', ['deadline_carga_armador' => '2026-11-11 14:30:00', 'de' => 'SHANGHAI']);
        $this->booking(2, 'FIFTEEN', ['deadline_carga_armador' => '2026-11-24 00:00:00']);
        $this->booking(3, 'OTHER', ['deadline_carga_armador' => '2026-11-12 00:00:00']);
        $this->booking(4, 'EXPORT', ['deadline_carga_armador' => '2026-11-11 00:00:00', 'impor_expor' => 'e']);

        $this->assertSame(2, app(ScheduleNotices::class)->cargoReady());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<li>TWO - Cliente &lt;A&gt; (SHANGHAI) - 11/11/2026</li>', $this->sentHtml());
        $this->assertStringContainsString('FIFTEEN', $this->sentHtml());
        $this->assertStringNotContainsString('OTHER', $this->sentHtml());
        $this->assertStringNotContainsString('EXPORT', $this->sentHtml());
    }

    public function test_sends_nothing_when_there_is_nothing_to_list(): void
    {
        $this->assertSame(0, app(ScheduleNotices::class)->pendingArrival());
        $this->assertSame(0, app(ScheduleNotices::class)->departuresHapag());
        $this->assertSame(0, app(ScheduleNotices::class)->cargoReady());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
        ], ...$attributes]);
    }
}
