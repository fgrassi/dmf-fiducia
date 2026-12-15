<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\BookingsWithoutNoteNotice;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingsWithoutNoteNoticeTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        DB::table('pessoa')->insert([
            ['pessoa_id' => 1, 'nome' => 'Cliente <A>'],
            ['pessoa_id' => 2, 'nome' => 'Zeta Agent'],
            ['pessoa_id' => 3, 'nome' => 'alfa Agent'],
            ['pessoa_id' => 3198, 'nome' => 'DMF'],
        ]);
    }

    public function test_lists_reviewed_maritime_imports_without_a_note_file_sorted_by_agent_and_eta(): void
    {
        $this->booking('ZETA', ['pessoa_id_representante' => 2]);
        $this->booking('ALFA-LATE', ['pessoa_id_representante' => 3, 'chegada_prevista' => '2026-12-01']);
        $this->booking('ALFA', ['pessoa_id_representante' => 3, 'chegada_prevista' => '2026-03-01']);
        $this->booking('NO-AGENT', ['pessoa_id_representante' => null]);
        $this->booking('DMF-AGENT', ['pessoa_id_representante' => 3198]);
        $this->booking('DEBIT', ['pessoa_id_representante' => 2]);
        $this->booking('CREDIT', ['pessoa_id_representante' => 2]);
        $this->booking('OTHER-FILE', ['pessoa_id_representante' => 2]);
        $this->booking('OLD-ETA', ['chegada_prevista' => '2025-12-31']);
        $this->booking('UNREVIEWED', ['revisao_despesas' => 'n']);
        $this->booking('CANCELED', ['finalizado' => 'c']);
        $this->booking('NO-STATUS', ['finalizado' => null, 'pessoa_id_representante' => 2]);
        $this->booking('EXPORT', ['impor_expor' => 'e']);
        $this->booking('AIR', ['tipo_embarque' => 'a']);
        $this->file('DEBIT', 27);
        $this->file('CREDIT', 35);
        $this->file('OTHER-FILE', 4);
        DB::table('fin_despesas_variadas')->insert(['agente_id' => 3, 'cmn_currencies_id' => 1, 'valor' => 10, 'booking' => 'ALFA']);

        $this->assertSame(6, app(BookingsWithoutNoteNotice::class)());
        $this->assertSame(['[Aviso] Embarques revisados sem nota anexada'], $this->sentSubjects()->all());
        $this->assertSame(['suporte1@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<th>Reserva</th><th>Cliente</th><th>Agente</th><th>ETA</th><th>Observação</th>', $this->sentHtml());
        $this->assertStringContainsString('<td>ALFA</td><td>Cliente &lt;A&gt;</td><td>alfa Agent</td><td>01/03/2026</td><td>Nota lançada, falta anexar o arquivo</td>', $this->sentHtml());
        $this->assertStringContainsString('<td>ALFA-LATE</td><td>Cliente &lt;A&gt;</td><td>alfa Agent</td><td>01/12/2026</td><td></td>', $this->sentHtml());
        $order = array_map(fn (string $booking) => strpos($this->sentHtml(), ">{$booking}<"), ['NO-AGENT', 'ALFA', 'ALFA-LATE', 'ZETA', 'OTHER-FILE', 'NO-STATUS']);
        $this->assertSame($order, collect($order)->sort()->values()->all());
        foreach (['DMF-AGENT', 'DEBIT', 'CREDIT', 'OLD-ETA', 'UNREVIEWED', 'CANCELED', 'EXPORT', 'AIR'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_sends_nothing_when_every_booking_has_its_note(): void
    {
        $this->booking('DEBIT', []);
        $this->file('DEBIT', 27);

        $this->assertSame(0, app(BookingsWithoutNoteNotice::class)());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(string $booking, array $attributes): void
    {
        DB::table('embarque')->insert([...[
            'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm',
            'revisao_despesas' => 's', 'finalizado' => 'n', 'chegada_prevista' => '2026-11-10',
            'pessoa_id_representante' => 2,
        ], ...$attributes]);
    }

    private function file(string $booking, int $type): void
    {
        DB::table('emb_embarque_files')->insert([
            'ref_embarque' => DB::table('embarque')->where('booking', $booking)->value('embarque_id'),
            'ref_file_type' => $type,
            'ref_file' => 'nota.pdf',
        ]);
    }
}
