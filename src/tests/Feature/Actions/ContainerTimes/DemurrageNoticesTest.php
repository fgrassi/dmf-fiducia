<?php

namespace Tests\Feature\Actions\ContainerTimes;

use App\Actions\ContainerTimes\Notices\DemurrageNotices;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DemurrageNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
        DB::table('vendedor')->insert(['vendedor_id' => 1, 'nome' => 'Vendedor', 'email' => 'vendedor@dmflog.com.br', 'receber_avisos' => 's', 'ctr_ferias' => 0]);
    }

    public function test_overdue_notice_lists_unreturned_containers_arrived_more_than_20_days_ago_and_emails_the_team(): void
    {
        $this->booking(1, 'OLD', arrival: '2026-10-20');
        $this->container(1, 'CTN1');
        $this->container(1, 'RETURNED', returned: '2026-11-01');
        $this->container(1, 'LCL', type: 20);
        $this->booking(2, 'RECENT', arrival: '2026-10-21');
        $this->container(2, 'CTN2');
        $this->booking(3, 'EXCLUDED', arrival: '2026-10-01', client: 6225);
        $this->container(3, 'CTN3');
        $this->booking(4, 'FULL', arrival: '2026-10-01', loading: 'f');
        $this->container(4, 'CTN4');
        $this->booking(5, 'NOARRIVAL', arrival: '2026-10-01', confirmed: false);
        $this->container(5, 'CTN5');

        $this->assertSame(1, app(DemurrageNotices::class)->overdue());
        $this->assertSame(['[Aviso] Containers Sem Data de Devolução +20 dias'], $this->sentSubjects()->all());
        $this->assertSame(['fz@dmflog.com.br', 'diego@dmflog.com.br', 'financeiro@dmflog.com.br', 'trackingimp@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>CTN1</td><td>OLD</td><td>Cliente &lt;A&gt;</td><td>20/10/2026</td><td>7</td><td>13</td>', $this->sentHtml());
        $this->assertStringNotContainsString('CTN2', $this->sentHtml());
    }

    public function test_overdue_notice_sends_nothing_when_no_container_qualifies(): void
    {
        $this->booking(1, 'RECENT', arrival: '2026-10-25');
        $this->container(1, 'CTN1');

        $this->assertSame(0, app(DemurrageNotices::class)->overdue());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    public function test_seller_notice_only_lists_containers_whose_days_since_arrival_are_a_multiple_of_5(): void
    {
        $this->booking(1, 'D25', arrival: '2026-10-15');
        $this->container(1, 'CTN25');
        $this->booking(2, 'D26', arrival: '2026-10-14');
        $this->container(2, 'CTN26');
        $this->booking(3, 'DUFRIO', arrival: '2026-10-15', client: 6225);
        $this->container(3, 'CTN-DUFRIO');

        $this->assertSame(1, app(DemurrageNotices::class)->overdueBySeller());
        $this->assertSame(['[Aviso] Containers Sem Data de Devolução +20 dias - Clientes: Vendedor'], $this->sentSubjects()->all());
        $this->assertSame(['vendedor@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('CTN25', $this->sentHtml());
        $this->assertStringNotContainsString('CTN26', $this->sentHtml());
    }

    public function test_seller_on_vacation_is_not_notified(): void
    {
        DB::table('vendedor')->update(['ctr_ferias' => 1]);
        $this->booking(1, 'D25', arrival: '2026-10-15');
        $this->container(1, 'CTN25');

        $this->assertSame(0, app(DemurrageNotices::class)->overdueBySeller());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    public function test_half_free_time_notice_lists_one_row_per_booking_until_the_free_time_limit(): void
    {
        // retirada 01/11: início 31/10, 9 dias, metade (round(14/2) = 7) atingida, limite 14/11
        $this->booking(1, 'HALF');
        $this->container(1, 'A', pickup: '2026-11-01', freeTime: 14);
        $this->container(1, 'B', pickup: '2026-11-01', freeTime: 14);
        $this->booking(2, 'EARLY');
        $this->container(2, 'C', pickup: '2026-11-07', freeTime: 14);
        $this->booking(3, 'EXPIRED');
        $this->container(3, 'D', pickup: '2026-10-01', freeTime: 14);
        $this->booking(4, 'CANCELED', status: 'c');
        $this->container(4, 'E', pickup: '2026-11-01', freeTime: 14);

        $this->assertSame(1, app(DemurrageNotices::class)->freeTimeHalfUsed());
        $this->assertSame(['[Aviso] Embarques com 50% ou mais de free time utilizado'], $this->sentSubjects()->all());
        $this->assertSame(['diego@dmflog.com.br', 'tracking@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>HALF</td><td>Cliente &lt;A&gt;</td><td>01/11/2026</td><td>14</td><td>14/11/2026</td><td>9</td>', $this->sentHtml());
        $this->assertStringNotContainsString('EARLY', $this->sentHtml());
        $this->assertStringNotContainsString('EXPIRED', $this->sentHtml());
    }

    public function test_half_free_time_counts_a_pickup_on_the_first_of_the_month(): void
    {
        $this->travelTo('2026-11-08');
        $this->booking(1, 'FIRST');
        $this->container(1, 'A', pickup: '2026-11-01', freeTime: 10);

        $this->assertSame(1, app(DemurrageNotices::class)->freeTimeHalfUsed());
    }

    public function test_list_notice_groups_equipment_by_booking_and_free_time_kind(): void
    {
        $this->booking(1, 'MIXED', freeTime: 5);
        $this->container(1, 'BOOKING-FT', pickup: '2026-11-01');
        $this->container(1, 'OWN-FT', pickup: '2026-11-01', freeTime: 3);
        $this->container(1, 'WITHIN', pickup: '2026-11-08', freeTime: 3);
        $this->booking(2, 'LCLONLY', goodsType: 20);
        $this->container(2, 'LCL1', pickup: '2026-10-01', freeTime: 3);

        $this->assertSame(2, app(DemurrageNotices::class)->overdueList());
        $this->assertSame(['[Aviso] Relação de Equipamentos sem Guia de Devolução'], $this->sentSubjects()->all());
        $this->assertSame(['suporte@dmflog.com.br'], $this->sentRecipients());
        $this->assertSame(2, substr_count($this->sentHtml(), '<td width="150px">Cliente &lt;A&gt;</td>'));
        $this->assertStringNotContainsString('WITHIN', $this->sentHtml());
        $this->assertStringNotContainsString('LCL1', $this->sentHtml());
    }

    public function test_client_notice_goes_to_the_demurrage_contacts_with_a_blind_copy_and_is_recorded_in_the_tracking(): void
    {
        $this->booking(1, 'CLIENT', freeTime: 5, invoice: 'INV1');
        $this->container(1, 'CTN1', pickup: '2026-11-01');
        $this->contact(1, 'cliente@exemplo.com', demurrage: 's');
        $this->contact(1, 'sem-aviso@exemplo.com', demurrage: 'n');
        DB::table('pessoa')->where('pessoa_id', 1)->update(['histCompleto' => 'true']);

        $this->assertSame(1, app(DemurrageNotices::class)->overdueToClients());
        $this->assertSame(['[Aviso] Equipamentos sem Guia de Devolução: CLIENT / INV1 / '], $this->sentSubjects()->all());
        $this->assertSame(['vendedor@dmflog.com.br', 'cliente@exemplo.com'], $this->sentRecipients());
        $this->assertSame(['tracking@dmflog.com.br'], $this->sentRecipients('bcc'));
        $this->assertSame(['info_demurrage@dmflog.com.br'], $this->sentRecipients('replyTo'));
        $this->assertStringContainsString('<b>Booking:</b> CLIENT  <b>Invoice:</b> INV1', $this->sentHtml());
        $this->assertStringContainsString('<td>CTN1</td><td>01/11/2026</td><td>5</td>', $this->sentHtml());
        $this->assertStringContainsString('Eventos/Events', $this->sentHtml());
        $this->assertSame(1, DB::table('transborda')->where('embarque_id', 1)->where('ref_frase_transborda', 35)->count());
    }

    public function test_client_notice_only_carries_the_event_history_when_the_client_wants_it(): void
    {
        $this->booking(1, 'CLIENT', freeTime: 5);
        $this->container(1, 'CTN1', pickup: '2026-11-01');
        $this->contact(1, 'cliente@exemplo.com', demurrage: 's');

        $this->assertSame(1, app(DemurrageNotices::class)->overdueToClients());
        $this->assertStringNotContainsString('Eventos/Events', $this->sentHtml());
        $this->assertSame(1, DB::table('transborda')->count());
    }

    public function test_client_notice_without_any_contact_sends_and_records_nothing(): void
    {
        DB::table('vendedor')->update(['receber_avisos' => 'n']);
        $this->booking(1, 'CLIENT', freeTime: 5);
        $this->container(1, 'CTN1', pickup: '2026-11-01');

        $this->assertSame(0, app(DemurrageNotices::class)->overdueToClients());
        $this->assertSame([], $this->sentSubjects()->all());
        $this->assertSame(0, DB::table('transborda')->count());
    }

    public function test_client_notice_skips_the_excluded_clients_and_air_shipments(): void
    {
        $this->booking(1, 'TRAMONTINI', freeTime: 5, client: 2894);
        $this->container(1, 'CTN1', pickup: '2026-11-01');
        $this->booking(2, 'AIR', freeTime: 5, type: 'a');
        $this->container(2, 'CTN2', pickup: '2026-11-01');

        $this->assertSame(0, app(DemurrageNotices::class)->overdueToClients());
    }

    public function test_ending_notice_warns_5_days_before_by_the_booking_free_time_and_10_or_15_by_the_container_one(): void
    {
        // hoje 09/11: 5 dias antes de retirada 04/11 + 10 = 14/11; 10 dias antes de 29/10 + 30 = 28/11 é 18/11 (não); 15 dias antes de 01/11 + 23 = 24/11 é 09/11
        $this->booking(1, 'FIVE', freeTime: 10);
        $this->container(1, 'A', pickup: '2026-11-04', freeTime: 99);
        $this->booking(2, 'FIFTEEN', freeTime: 1);
        $this->container(2, 'B', pickup: '2026-11-01', freeTime: 23);
        $this->booking(3, 'LATER', freeTime: 1);
        $this->container(3, 'C', pickup: '2026-10-29', freeTime: 30);
        $this->booking(4, 'TRAMONTINI', freeTime: 10, client: 2894);
        $this->container(4, 'D', pickup: '2026-11-04', freeTime: 99);
        foreach ([1, 2, 3, 4] as $booking) {
            $this->contact($booking, "c{$booking}@exemplo.com", demurrage: 's');
        }

        $this->assertSame(2, app(DemurrageNotices::class)->freeTimeEndingToClients());
        $this->assertSame(
            ['[Aviso] Free-time demurrage próximo a expirar: FIVE / ', '[Aviso] Free-time demurrage próximo a expirar: FIFTEEN / '],
            $this->sentSubjects()->all(),
        );
        $this->assertSame(0, DB::table('transborda')->count());
    }

    public function test_free_hand_notice_lists_only_free_hand_containers_of_any_client(): void
    {
        $this->booking(1, 'FREE', arrival: '2026-10-01', client: 6225, loading: 'f', type: 'a');
        $this->container(1, 'CTN-FREE');
        $this->booking(2, 'NORMAL', arrival: '2026-10-01');
        $this->container(2, 'CTN-NORMAL');

        $this->assertSame(1, app(DemurrageNotices::class)->freehandOverdue());
        $this->assertSame(['[Aviso] Containers Sem Data de Devolução +20 dias (Free Hand)'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br', 'marcia@dmflog.com.br', 'trackingimp@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('CTN-FREE', $this->sentHtml());
        $this->assertStringNotContainsString('CTN-NORMAL', $this->sentHtml());
    }

    public function test_free_hand_seller_notice_goes_every_day_not_only_on_multiples_of_5(): void
    {
        $this->booking(1, 'D26', arrival: '2026-10-14', loading: 'f');
        $this->container(1, 'CTN26');

        $this->assertSame(1, app(DemurrageNotices::class)->freehandOverdueBySeller());
        $this->assertSame(['vendedor@dmflog.com.br'], $this->sentRecipients());
        $this->assertSame(['[Aviso] Containers Sem Data de Devolução +20 dias (Free Hand)'], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $extra */
    private function booking(int $id, string $booking, string $arrival = '2026-10-01', int $client = 1, string $loading = 'c', bool $confirmed = true, ?int $freeTime = 7, string $type = 'm', string $status = 'n', int $goodsType = 1, ?string $invoice = null): void
    {
        DB::table('embarque')->insert([
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => $client, 'vendedor_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => $type,
            'loading_type' => $loading, 'chegada_efetiva' => $arrival, 'free_time' => $freeTime, 'finalizado' => $status, 'invoice' => $invoice,
        ]);
        DB::table('mercadoria')->insert(['embarque_id' => $id, 'tipo_container_id' => $goodsType]);
        $confirmed && DB::table('arrival_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
    }

    private function container(int $booking, string $name, ?string $pickup = null, ?int $freeTime = null, ?string $returned = null, int $type = 1): void
    {
        DB::table('fin_demurrage')->insert([
            'container' => $name, 'ref_embarque' => $booking, 'ref_tipo_container' => $type, 'data_retirada' => $pickup,
            'data_devolucao' => $returned, 'free_time' => $freeTime, 'created_at' => '2026-10-01', 'created_by' => 1,
        ]);
    }

    private function contact(int $booking, string $email, string $demurrage): void
    {
        $user = DB::table('usuario')->insertGetId(['nome' => $email, 'email' => $email, 'receber_avisos_demurrage' => $demurrage, 'status' => 1]);
        DB::table('embarque_contato_cliente')->insert(['embarque_id' => $booking, 'usuario_id' => $user]);
    }
}
