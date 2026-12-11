<?php

namespace Tests\Feature\Actions\Reports;

use App\Actions\Reports\ClientVolumeReports;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ClientVolumeReportsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('pessoa')->insert([['pessoa_id' => 11688, 'nome' => 'Agro'], ['pessoa_id' => 5674, 'nome' => 'Benoit'], ['pessoa_id' => 2164, 'nome' => 'Soprano'], ['pessoa_id' => 6473, 'nome' => 'Centerlux'], ['pessoa_id' => 1, 'nome' => 'Outro']]);
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Shanghai']]);
        DB::table('tipo_container')->insert(['tipo_container_id' => 1, 'nome' => "40'HC", 'tipo' => '40']);
    }

    public function test_agro_report_lists_last_months_departures_with_the_container_discount(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $this->booking(1, 11688, 'IN', '2026-11-10', containers: 2, extra: ['invoice' => 'INV-1']);
        $this->booking(2, 11688, 'EDGE', '2026-11-30', containers: 1);
        $this->booking(3, 11688, 'OCTOBER', '2026-10-31');
        $this->booking(4, 11688, 'NOT-DEPARTED', '2026-11-10', departed: false);
        $this->booking(5, 11688, 'AIR', '2026-11-10', extra: ['tipo_embarque' => 'a']);
        $this->booking(6, 1, 'OTHER', '2026-11-10');

        $this->assertSame(2, app(ClientVolumeReports::class)->agro());

        $this->assertSame(['Relação de Reservas AGRO INTERNATIONAL'], $this->sentSubjects()->all());
        $this->assertSame(['it@dmflog.com.br', 'marcia@dmflog.com.br'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('reservas embarcadas da empresa AGRO INTERNATIONAL no mês anterior', $html);
        $this->assertStringContainsString('IN/INV-1', $html);
        $this->assertStringContainsString('10/11/2026', $html);
        $this->assertStringContainsString('<li>2*40&#039;HC</li>', $html);
        $this->assertStringContainsString('total de 3 containers embarcados, o que gerou um desconto de R$150,00', $html);
        $this->assertStringContainsString('desconto máximo', $html);
        foreach (['OCTOBER', 'NOT-DEPARTED', 'AIR', 'OTHER'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $html);
        }
    }

    public function test_reports_only_go_out_on_the_first_day_and_say_so_when_empty(): void
    {
        $this->travelTo('2026-12-02 08:00:00');
        $this->assertSame(0, app(ClientVolumeReports::class)->agro());
        $this->assertCount(0, $this->sentSubjects());

        $this->travelTo('2026-12-01 08:00:00');
        $this->assertSame(0, app(ClientVolumeReports::class)->agro());
        $this->assertStringContainsString('Nenhuma reserva no período.', $this->sentHtml());
        $this->assertStringContainsString('total de 0 containers', $this->sentHtml());
    }

    public function test_centerlux_report_is_quarterly_and_only_imports(): void
    {
        $this->travelTo('2026-11-01 08:00:00');
        $this->assertSame(0, app(ClientVolumeReports::class)->centerlux());
        $this->assertCount(0, $this->sentSubjects());

        $this->travelTo('2026-12-01 08:00:00');
        $this->booking(1, 6473, 'DEC-START', '2026-09-01', operation: 'i');
        $this->booking(2, 6473, 'NOV', '2026-11-30', operation: 'i');
        $this->booking(3, 6473, 'BEFORE', '2026-08-31', operation: 'i');
        $this->booking(4, 6473, 'EXPORT', '2026-10-10', operation: 'e');

        $this->assertSame(2, app(ClientVolumeReports::class)->centerlux());
        $html = $this->sentHtml();
        $this->assertStringContainsString('de 01/09/2026 até 30/11/2026', $html);
        $this->assertStringContainsString('total de 2 containers', $html);
        $this->assertStringNotContainsString('BEFORE', $html);
        $this->assertStringNotContainsString('EXPORT', $html);
    }

    public function test_sopranos_discount_uses_the_lower_discount_in_its_quarter(): void
    {
        $this->travelTo('2026-10-01 08:00:00');
        $this->booking(1, 2164, 'SOP', '2026-07-15', operation: 'i', containers: 3);

        $this->assertSame(1, app(ClientVolumeReports::class)->sopranoDiscount());
        $this->assertStringContainsString('desconto de R$120,00', $this->sentHtml());
    }

    public function test_benoit_report_counts_each_booking_once_and_only_normal_maritime_charges(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        $this->booking(1, 5674, 'PAID', '2026-10-20', containers: 2);
        $this->booking(2, 5674, 'EXTRA', '2026-10-20');
        $this->booking(3, 5674, 'AIR', '2026-10-20', extra: ['tipo_embarque' => 'a']);
        $this->charge(1, 1, 1, '2026-11-05');
        $this->charge(2, 1, 1, '2026-11-20');
        $this->charge(3, 2, 2, '2026-11-05');
        $this->charge(4, 3, 1, '2026-11-05');
        $this->charge(5, 1, 1, '2026-10-30');

        $this->assertSame(2, app(ClientVolumeReports::class)->benoit());

        $this->assertSame(['Relação de Reservas BENOIT'], $this->sentSubjects()->all());
        $html = $this->sentHtml();
        $this->assertSame(2, substr_count($html, 'PAID/'));
        $this->assertStringContainsString('05/11/2026', $html);
        $this->assertStringContainsString('20/11/2026', $html);
        $this->assertStringContainsString('total de 2 containers embarcados.', $html);
        $this->assertStringNotContainsString('EXTRA', $html);
        $this->assertStringNotContainsString('AIR', $html);
    }

    public function test_soprano_report_lists_all_paid_charges_with_the_ptax_of_the_day(): void
    {
        $this->travelTo('2026-12-01 08:00:00');
        DB::table('fin_charges_types')->insert([['id' => 1, 'name' => 'Normal', 'prefix' => ''], ['id' => 3, 'name' => 'Demurrage', 'prefix' => '']]);
        DB::table('fin_currencies_rates_values')->insert(['ref_currency_rate' => 1, 'rate_date' => '2026-11-05', 'rate' => 5.4321, 'created_by' => 1]);
        $this->booking(1, 2164, 'SOP', '2026-10-20', containers: 1);
        DB::table('bl')->insert(['bl_id' => 1, 'embarque_id' => 1, 'bl' => 'BL-9']);
        $this->charge(1, 1, 1, '2026-11-05', bl: 1);
        $this->charge(2, 1, 3, '2026-11-06');

        $this->assertSame(2, app(ClientVolumeReports::class)->soprano());

        $html = $this->sentHtml();
        foreach (['Normal', 'Demurrage', 'BL-9', 'nameless BL', '5,4321', 'SOP/'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
    }

    private function booking(int $id, int $client, string $booking, string $departure, bool $departed = true, int $containers = 1, string $operation = 'i', array $extra = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => $client, 'pessoa_id_cliente' => $client, 'impor_expor' => $operation, 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'house_bl' => '', 'invoice' => '', 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'saida_efetiva' => $departure,
        ], ...$extra]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
        DB::table('mercadoria')->insert(['embarque_id' => $id, 'quantidade' => $containers, 'tipo_container_id' => 1]);
    }

    private function charge(int $id, int $booking, int $type, string $paidAt, ?int $bl = null): void
    {
        DB::table('fin_charges')->insert(['id' => $id, 'ref_booking' => $booking, 'ref_type' => $type, 'payment_date' => $paidAt, 'ref_bl' => $bl, 'created_at' => '2026-10-01']);
    }
}
