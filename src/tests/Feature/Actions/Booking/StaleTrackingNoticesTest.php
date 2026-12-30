<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\StaleTrackingNotices;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class StaleTrackingNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
    }

    public function test_export_notice_lists_bookings_whose_last_tracking_is_three_days_old_or_more(): void
    {
        $this->booking(1, 'STALE-NEWER', 'e', [$this->tracking('2026-11-06')]);
        $this->booking(2, 'STALE-OLDER', 'e', [$this->tracking('2026-10-15')]);
        $this->booking(3, 'RECENT', 'e', [$this->tracking('2026-11-05'), $this->tracking('2026-11-07')]);
        $this->booking(4, 'ANCIENT', 'e', [$this->tracking('2026-09-01')]);
        $this->booking(5, 'PAYMENT-ONLY', 'e', [$this->tracking('2026-11-01', 'Payment received')]);
        $this->booking(6, 'PAYMENT-RECENT', 'e', [$this->tracking('2026-11-01'), $this->tracking('2026-11-08', 'Payment request')]);
        $this->booking(7, 'NO-DEPARTURE', 'e', [$this->tracking('2026-11-01')], departed: false);
        $this->booking(8, 'IMPORT', 'i', [$this->tracking('2026-11-01')]);
        $this->booking(9, 'CLOSED', 'e', [$this->tracking('2026-11-01')], ['finalizado' => 's']);
        $this->booking(10, 'NO-TRACKING', 'e', []);

        $this->assertSame(2, app(StaleTrackingNotices::class)->staleExports());
        $this->assertSame(['[Aviso] Atualizar Reserva de Exportação'], $this->sentSubjects()->all());
        $this->assertSame(['exportacao@dmflog.com.br', 'trackingimp@dmflog.com.br', 'diego@dmflog.com.br', 'docimp3@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>STALE-OLDER</td><td>Cliente &lt;A&gt;</td>', $this->sentHtml());
        $this->assertStringContainsString('<td>15/10/2026</td></tr><tr><td>STALE-NEWER</td>', $this->sentHtml());
        foreach (['RECENT', 'ANCIENT', 'PAYMENT-ONLY', 'PAYMENT-RECENT', 'NO-DEPARTURE', 'IMPORT', 'CLOSED', 'NO-TRACKING'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_sends_nothing_when_no_booking_is_stale(): void
    {
        $this->assertSame(0, app(StaleTrackingNotices::class)->staleExports());
        $this->assertSame(0, app(StaleTrackingNotices::class)->staleImports());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @return array{data_reg: string, descr: string} */
    private function tracking(string $date, string $text = 'Cargo gated in'): array
    {
        return ['data_reg' => $date, 'descr' => $text];
    }

    /**
     * @param  list<array{data_reg: string, descr: string}>  $trackings
     * @param  array<string, mixed>  $attributes
     */
    private function booking(int $id, string $booking, string $type, array $trackings, array $attributes = [], bool $departed = true): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => $type, 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'dteCadastro' => '2026-01-01',
        ], ...$attributes]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
        foreach ($trackings as $tracking) {
            DB::table('transborda')->insert(['embarque_id' => $id, ...$tracking]);
        }
    }
}
