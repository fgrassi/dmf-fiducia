<?php

namespace Tests\Feature\Actions\Booking\Tracking;

use App\Actions\Booking\Tracking\SendBookingMade;
use App\Actions\Booking\Tracking\SendDeadlineUpdate;
use App\Models\Embarque;
use App\Models\Transborda;
use App\Models\User;
use DomainException;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingEmailsTest extends TestCase
{
    use LegacySchema;

    private User $user;

    /** @var list<Email> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'mail.always_to' => null]);
        Event::listen(MessageSent::class, function (MessageSent $event) {
            $this->mails[] = $event->message;
        });
        $this->travelTo('2026-11-30 10:00');
        $this->user = User::find($this->row('usuario', ['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking', 'email' => 'ana@dmf.test']));
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'RIO GRANDE', 'uncode' => 'BRRIG'], ['porto_id' => 2, 'nome' => 'SEMARANG', 'uncode' => 'IDSRG']]);
        DB::table('navio')->insert([['navio_id' => 1, 'nome' => 'PRIMEIRO'], ['navio_id' => 2, 'nome' => 'DESTINO <X>']]);

        foreach ([16 => 'Booking Made', 27 => 'Booking Programado', 114 => '*** IMPORTANTE – ATUALIZAÇÃO DE DEADLINES ***'] as $id => $name) {
            $this->row('frase_transborda', ['id' => $id, 'valor' => $name]);
        }
    }

    public function test_the_export_booking_made_is_saved_as_html_and_sent_to_the_booking_contacts(): void
    {
        $booking = $this->booking('e', ['navio_id_destino' => 2]);
        $this->row('mercadoria', ['embarque_id' => $booking->getKey(), 'quimico' => 1]);
        $this->contact($booking, 'embarque_contato', 'shipper@c.test');

        $this->assertTrue(app(SendBookingMade::class)($booking, $this->user));

        $tracking = Transborda::sole();
        $this->assertStringStartsWith(
            'BOOKING MADE:<br>This is a system automatic confirmation.<br>The shipper will be receiving another e-mail with all your booking details.<br>Vessel: DESTINO &lt;X&gt;<br>VG: 10W<br>ETD RIO GRANDE: December/12/2026<br>ETA SEMARANG: January/26/2027<br/><br/>• Cargas Perigosas',
            $tracking->descr,
        );
        $this->assertEquals([16, '2026-11-30', $this->user->getKey()], [$tracking->ref_frase_transborda, $tracking->data_reg->toDateString(), $tracking->usuario_id]);
        $this->assertSame(['shipper@c.test'], $this->addresses($this->mails[0]->getTo()));
        $this->assertStringContainsString('Vessel: DESTINO &lt;X&gt;<br', $this->mails[0]->getHtmlBody());
        $this->assertStringNotContainsString('&lt;br', $this->mails[0]->getHtmlBody());
    }

    public function test_the_import_schedule_uses_portuguese_months_and_omits_the_blank_voyage(): void
    {
        $booking = $this->booking('i', ['vg' => null, 'saida_prevista' => '2026-03-05']);
        $this->contact($booking, 'embarque_contato_cliente', 'cliente@c.test');

        app(SendBookingMade::class)($booking, $this->user);

        $this->assertSame(
            'BOOKING PROGRAMADO CONFORME SEGUE:<br><br>Navio: PRIMEIRO<br>ETD RIO GRANDE: 05/MARÇO/2026<br>ETA SEMARANG: 26/JANEIRO/2027',
            Transborda::sole()->descr,
        );
        $this->assertEquals(27, Transborda::sole()->ref_frase_transborda);
    }

    public function test_nothing_is_saved_with_missing_data(): void
    {
        $booking = $this->booking('e', ['vg' => '', 'chegada_prevista' => null]);
        $this->contact($booking, 'embarque_contato', 'shipper@c.test');

        $this->assertRefused(fn () => app(SendBookingMade::class)($booking, $this->user), 'É necessário informar: VG, ETA.');
    }

    public function test_nothing_is_saved_without_a_valid_recipient(): void
    {
        $booking = $this->booking('e');
        $this->contact($booking, 'embarque_contato', 'sem-arroba');

        $this->assertRefused(fn () => app(SendBookingMade::class)($booking, $this->user), 'Nenhum contato com e-mail válido');
    }

    public function test_the_deadline_update_goes_to_its_own_contacts_with_the_two_copies(): void
    {
        $booking = $this->booking('e', ['despachante_id' => 8, 'cliente_id' => 3, 'dead_line_draft_armador' => '2026-12-09 12:00:00', 'dead_line_carga_time' => null]);
        $this->contact($booking, 'embarque_contato_cliente', 'cliente@c.test');
        $this->contact($booking, 'embarque_contato', 'shipper@c.test');
        // O Consignee recebe o rastreamento comum, mas não o Deadline Update.
        $this->contact($booking, 'embarque_contato_importador', 'consignee@c.test');

        foreach ([['broker@c.test', 't', 'e'], ['broker-impo@c.test', 't', 'i'], ['broker-cobranca@c.test', 'c', 'e']] as $i => [$email, $type, $operation]) {
            $contact = $this->row('despachante_contato', ['id' => $i + 1, 'ref_despachante' => 8, 'name' => 'D', 'email' => $email, 'status' => 1, 'impor_expor' => $operation]);
            $this->row('pessoa_contato_despachante', ['pessoa_id' => 3, 'despachante_id' => 8, 'despachante_contato_id' => $contact, 'tipo' => $type]);
        }

        $this->assertTrue(app(SendDeadlineUpdate::class)($booking, $this->user));

        $to = collect($this->mails)->flatMap(fn (Email $mail) => $this->addresses($mail->getTo()))->sort()->values()->all();
        $this->assertSame(['broker@c.test', 'cliente@c.test', 'shipper@c.test'], $to);

        foreach ($this->mails as $mail) {
            $this->assertSame(['draft@dmflog.com.br', 'exportacao@dmflog.com.br'], $this->addresses($mail->getCc()));
            $this->assertStringContainsString('ATUALIZAÇÃO DE DEADLINES', $mail->getSubject());
        }

        $this->assertStringContainsString('<p>Deadline DRAFT: 09-12-2026 12:00<br>Deadline CARGA/LIBERAÇÃO: <br>ETD: 12/12/2026</p>', Transborda::sole()->descr);
    }

    public function test_the_deadline_update_needs_at_least_one_deadline(): void
    {
        $booking = $this->booking('e');
        $this->contact($booking, 'embarque_contato', 'shipper@c.test');

        $this->assertRefused(fn () => app(SendDeadlineUpdate::class)($booking, $this->user), 'Informe o Dead line Draft');
    }

    #[DataProvider('visibility')]
    public function test_who_sees_each_button(string $operation, string $mode, string $credentials, bool $bookingMade, bool $deadline): void
    {
        $booking = $this->booking($operation, ['tipo_embarque' => $mode]);
        DB::table('usuario')->update(['credentials' => $credentials]);
        $user = $this->user->refresh();

        $this->assertSame([$bookingMade, $deadline], [SendBookingMade::allows($booking, $user), SendDeadlineUpdate::allows($booking, $user)]);
    }

    public static function visibility(): array
    {
        return [
            'exportação marítima' => ['e', 'm', 'booking', true, true],
            'importação marítima' => ['i', 'm', 'booking', true, false],
            'aérea' => ['e', 'a', 'booking', false, false],
            'usuário só de importação na exportação' => ['e', 'm', 'booking,import', false, false],
        ];
    }

    private function assertRefused(callable $send, string $message): void
    {
        try {
            $send();
            $this->fail('Deveria recusar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertSame(0, Transborda::count());
        $this->assertSame([], $this->mails);
    }

    private function booking(string $operation, array $columns = []): Embarque
    {
        return Embarque::find($this->row('embarque', [
            'booking' => 'BKG1', 'impor_expor' => $operation, 'tipo_embarque' => 'm', 'vg' => '10W', 'navio_id' => 1,
            'saida_prevista' => '2026-12-12', 'chegada_prevista' => '2027-01-26', 'porto_origem_id' => 1, 'porto_destino_id' => 2, ...$columns,
        ]));
    }

    private function contact(Embarque $booking, string $table, string $email): void
    {
        $user = $this->row('usuario', ['nome' => $email, 'email' => $email, 'status' => 1, 'receber_avisos' => 's']);
        DB::table($table)->insert(['embarque_id' => $booking->getKey(), 'usuario_id' => $user]);
    }

    /** As colunas obrigatórias que o teste não usa recebem zero. */
    private function row(string $table, array $values): int
    {
        $required = collect(DB::select("pragma table_info({$table})"))
            ->filter(fn (object $column) => $column->notnull && $column->dflt_value === null && ! $column->pk)
            ->mapWithKeys(fn (object $column) => [$column->name => 0]);

        return DB::table($table)->insertGetId([...$required->all(), ...$values]);
    }

    private function addresses(array $addresses): array
    {
        return array_map(fn ($address) => $address->getAddress(), $addresses);
    }
}
