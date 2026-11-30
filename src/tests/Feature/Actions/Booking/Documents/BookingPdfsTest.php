<?php

namespace Tests\Feature\Actions\Booking\Documents;

use App\Actions\Booking\Documents\BookingConfirmationPdf;
use App\Actions\Booking\Documents\BookingCoverPdf;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingPdfsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 10:00');
        DB::table('config_pdf')->insert(['config_pdf_id' => 1, 'observacao' => "Condições\ngerais", 'descricao' => 'x']);
    }

    #[DataProvider('bookings')]
    public function test_renders_the_confirmation_and_the_cover_of_each_kind_of_booking(string $operation, string $mode, int $minimumPages): void
    {
        $booking = $this->booking($operation, $mode, ['comentarios' => str_repeat("Linha de comentário\n", 5), 'local_retirada' => 'Terminal A', 'trading_id' => 4]);
        $this->expense($booking);
        DB::table('mercadoria')->insert(['embarque_id' => $booking->getKey(), 'nome' => 'Peças', 'quantidade' => 2]);
        DB::table('bl_online_tokens')->insert($this->required('bl_online_tokens', ['booking_id' => $booking->getKey(), 'url' => 'https://bl.test/x', 'created_at' => '2026-11-01 10:00:00']));

        foreach ([BookingConfirmationPdf::CONFIRMATION, BookingConfirmationPdf::UPDATE] as $kind) {
            $pdf = app(BookingConfirmationPdf::class)->render($booking, $kind);
            $this->assertGreaterThanOrEqual($minimumPages, $pdf->getNumPages());
            $this->assertStringStartsWith('%PDF', $pdf->Output('', 'S'));
        }

        $cover = app(BookingCoverPdf::class)->render($booking);
        $this->assertSame(2, $cover->getNumPages());
        $this->assertStringStartsWith('%PDF', $cover->Output('', 'S'));
    }

    public static function bookings(): array
    {
        return [
            'exportação marítima: reserva, condições e taxas' => ['e', 'm', 3],
            'importação marítima' => ['i', 'm', 1],
            'importação aérea' => ['i', 'a', 1],
        ];
    }

    public function test_who_gets_the_confirmation_and_the_cover(): void
    {
        $this->assertFalse(BookingConfirmationPdf::allows($this->booking('e', 'a')));
        $this->assertTrue(BookingCoverPdf::allows($this->booking('e', 'a')));
        $this->assertFalse(BookingConfirmationPdf::allows($this->booking('i', 'm', ['finalizado' => 'c'])));
        $this->assertFalse(BookingCoverPdf::allows($this->booking('i', 's')));
    }

    public function test_the_confirmation_hides_the_document_expenses_and_formats_the_deadlines(): void
    {
        $booking = $this->booking('e', 'm', ['dead_line_vgm' => '2026-12-05 18:00:00', 'dead_line_carga' => 'no terminal', 'dead_line_draft_armador' => null]);
        $this->expense($booking, ['selling_rate' => 10]);
        $this->expense($booking, ['selling_rate' => 20, 'ctrl3' => '1']);
        $service = app(BookingConfirmationPdf::class);

        $this->assertSame([10.0], $service->visibleExpenses($booking)->map(fn (object $row) => (float) $row->selling_rate)->all());
        $this->assertSame(
            ['(SUBJECT TO CHANGE)', '05/12/2026 AS 18:00:00 HS (SUBJECT TO CHANGE)', 'no terminal (SUBJECT TO CHANGE)', '(SUBJECT TO CHANGE)'],
            array_map(trim(...), array_values($service->deadlineLines($booking->fresh()))),
        );
    }

    public function test_the_imo_deadline_falls_back_to_the_date_and_the_incoterm_comes_from_its_register(): void
    {
        DB::table('incoterm')->insert(['incoterm_id' => 9, 'nome' => 'FOB']);
        $booking = $this->booking('e', 'm', ['dead_line_imo' => '2026-12-03 09:30:00', 'lista_embarque' => '', 'incoterm_id' => 9]);

        $this->assertSame('03/12/2026 09:30:00 (SUBJECT TO CHANGE)', app(BookingConfirmationPdf::class)->deadlineLines($booking)['Cut Off IMO / Dead line IMO']);
        $this->assertSame('FOB', $booking->incotermName());
    }

    public function test_long_conditions_never_share_a_page_with_the_late_fees(): void
    {
        $booking = $this->booking('e', 'm');
        $short = app(BookingConfirmationPdf::class)->render($booking, BookingConfirmationPdf::CONFIRMATION)->getNumPages();
        DB::table('config_pdf')->update(['observacao' => str_repeat("Condição longa do transporte.\n", 130)]);

        $long = app(BookingConfirmationPdf::class)->render($booking, BookingConfirmationPdf::CONFIRMATION)->getNumPages();

        $this->assertSame($short + 1, $long);
    }

    public function test_register_texts_keep_only_plain_formatting_in_the_pdf(): void
    {
        $dirty = '<p style="x">Texto <strong onclick="a">forte</strong> &amp; 2 < 3</p><img src="/etc/passwd"><a href="http://interno">link</a>'
            .'<tcpdf method="Image" params="x" /><br/><b data-x="<img src=y>">fim</b>';

        $clean = app(BookingConfirmationPdf::class)->safeMarkup($dirty);

        $this->assertStringContainsString('<p>Texto <strong>forte</strong> &amp; 2 &lt; 3</p>', $clean);
        $this->assertStringContainsString('link<br/>', $clean);
        $this->assertDoesNotMatchRegularExpression('/<[^>]*(src|href|style|onclick|data-)|<(img|a|tcpdf)\b/i', $clean);
    }

    public function test_the_dangerous_cargo_warning_comes_from_the_goods(): void
    {
        $booking = $this->booking('e', 'm');
        $service = app(BookingConfirmationPdf::class);
        DB::table('mercadoria')->insert(['embarque_id' => $booking->getKey(), 'quimico' => 1, 'carga_perigosa' => 0]);
        $this->assertFalse($service->flagsDangerousCargo($booking));

        DB::table('mercadoria')->insert(['embarque_id' => $booking->getKey(), 'quimico' => 0, 'carga_perigosa' => 1]);

        $this->assertTrue($service->flagsDangerousCargo($booking));
    }

    public function test_the_draft_recipients_are_the_marked_contacts_and_who_receives_documents(): void
    {
        $booking = $this->booking('i', 'm', ['trading_id' => 4, 'cliente_id' => 9]);
        DB::table('trading')->insert($this->required('trading', ['trading_id' => 4, 'nome' => 'Trade Co']));

        foreach ([[1, 'Marcado', 1, 1], [2, 'Sem draft', 0, 1], [3, 'Inativo', 1, 0]] as [$id, $name, $draft, $status]) {
            DB::table('trading_contato')->insert($this->required('trading_contato', ['trading_contato_id' => $id, 'trading_id' => 4, 'nome' => $name, 'email' => "{$id}@t.test", 'status' => $status]));
            DB::table('pessoa_contato_trading')->insert($this->required('pessoa_contato_trading', ['pessoa_id' => 9, 'trading_contato_id' => $id, 'trading_id' => 4, 'draft' => $draft]));
        }

        $user = DB::table('usuario')->insertGetId(['nome' => 'Docs', 'email' => 'docs@c.test', 'status' => 1, 'receber_documentos' => 's']);
        DB::table('embarque_contato_importador')->insert(['embarque_id' => $booking->getKey(), 'usuario_id' => $user]);

        $this->assertSame(
            [['Trade Co', 'Marcado', '1@t.test'], ['Consignee', 'Docs', 'docs@c.test']],
            app(BookingConfirmationPdf::class)->draftRecipients($booking),
        );
    }

    public function test_the_cover_shows_the_percentage_when_there_is_no_rate(): void
    {
        $booking = $this->booking('i', 'm');
        $this->expense($booking, ['buying_rate' => 0, 'buying_rate_perc' => 2.5, 'selling_rate' => 0, 'all_in' => '1', 'billing' => 'f']);

        $row = app(BookingCoverPdf::class)->costRows($booking)[0];

        $this->assertSame(['2,50 %', '0,00', 'FI'], [$row['buying'], $row['selling'], $row['billing']]);
    }

    private function booking(string $operation, string $mode, array $columns = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BKG/1', 'impor_expor' => $operation, 'tipo_embarque' => $mode, 'saida_prevista' => '2026-12-01', 'chegada_prevista' => '2026-12-20', ...$columns]));
    }

    private function expense(Embarque $booking, array $columns = []): void
    {
        DB::table('fin_expenses')->insertOrIgnore(['id' => 500, 'name' => 'Frete', 'ref_unity' => 5]);
        DB::table('fin_expenses_values')->insert(['ref_embarque' => $booking->getKey(), 'ref_expense' => 500, ...$columns]);
    }

    /** As colunas obrigatórias que o teste não usa recebem zero. @return array<string, mixed> */
    private function required(string $table, array $values): array
    {
        return [
            ...collect(DB::select("pragma table_info({$table})"))
                ->filter(fn (object $column) => $column->notnull && $column->dflt_value === null && ! $column->pk)
                ->mapWithKeys(fn (object $column) => [$column->name => 0])
                ->all(),
            ...$values,
        ];
    }
}
