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
