<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\ShipmentNotices;
use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ShipmentNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
    }

    public function test_lcl_notice_lists_departed_maritime_lcl_without_confirmed_arrival(): void
    {
        $this->booking(1, 'LATE', ['chegada_prevista' => '2026-12-05']);
        $this->booking(2, 'SOON', ['chegada_prevista' => '2026-11-20']);
        $this->booking(3, 'ARRIVED', ['chegada_efetiva' => '2026-11-01']);
        $this->booking(4, 'OLD', ['dteCadastro' => '2018-12-31']);
        $this->booking(5, 'CANCELED', ['finalizado' => 'c']);
        $this->booking(6, 'AIR', ['tipo_embarque' => 'a']);
        $this->booking(7, 'NO-DEPARTURE', [], departed: false);
        $this->booking(8, 'FCL', [], goodsType: 1);

        $this->assertSame(2, app(ShipmentNotices::class)->lclPending());
        $this->assertSame(['[Aviso] Relação de embarques LCL'], $this->sentSubjects()->all());
        $this->assertSame(['tracking@dmflog.com.br', 'diego@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>SOON</td><td>Cliente &lt;A&gt;</td><td>20/11/2026</td></tr><tr><td>LATE</td>', $this->sentHtml());
        foreach (['ARRIVED', 'OLD', 'CANCELED', 'AIR', 'NO-DEPARTURE', 'FCL'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_list_table_uses_the_fields_chosen_on_the_notices_screen(): void
    {
        $this->booking(1, 'SOON', ['chegada_prevista' => '2026-11-20', 'saida_prevista' => '2026-10-01']);
        $this->booking(2, 'LATE', ['chegada_prevista' => '2026-12-05', 'saida_prevista' => '2026-10-15']);
        app(UpdateNoticeSetting::class)(Notice::LclPending, ['columns' => [['field' => 'etd', 'label' => null], ['field' => 'reserva', 'label' => 'Booking <ref>']]]);

        app(ShipmentNotices::class)->lclPending();

        $this->assertStringContainsString('<tr><th>ETD</th><th>Booking &lt;ref&gt;</th></tr><tr><td>01/10/2026</td><td>SOON</td></tr><tr><td>15/10/2026</td><td>LATE</td></tr></table>', $this->sentHtml());
    }

    public function test_free_hand_notice_lists_open_pending_items_with_eta_within_fourteen_days(): void
    {
        $this->booking(1, 'PENDING', ['loading_type' => 'f', 'chegada_prevista' => '2026-11-23']);
        DB::table('controle_free_hand')->insert(['embarque_id' => 1, 'status' => 0]);
        $this->booking(2, 'OVERDUE', ['loading_type' => 'f', 'chegada_prevista' => '2026-10-01']);
        DB::table('controle_free_hand')->insert(['embarque_id' => 2, 'status' => 0]);
        $this->booking(3, 'FAR', ['loading_type' => 'f', 'chegada_prevista' => '2026-11-24']);
        DB::table('controle_free_hand')->insert(['embarque_id' => 3, 'status' => 0]);
        $this->booking(4, 'DONE', ['loading_type' => 'f']);
        DB::table('controle_free_hand')->insert(['embarque_id' => 4, 'status' => 1]);
        $this->booking(5, 'NOT-FREE-HAND', ['loading_type' => 'c']);
        DB::table('controle_free_hand')->insert(['embarque_id' => 5, 'status' => 0]);

        $this->assertSame(2, app(ShipmentNotices::class)->freeHandPending());
        $this->assertSame(['[Aviso] Pendência de Free Hand'], $this->sentSubjects()->all());
        $this->assertSame(['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp5@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>OVERDUE</td><td>Cliente &lt;A&gt;</td><td>01/10/2026</td></tr><tr><td>PENDING</td>', $this->sentHtml());
        $this->assertStringNotContainsString('>FAR<', $this->sentHtml());
    }

    public function test_sends_nothing_when_there_is_nothing_to_list(): void
    {
        $this->assertSame(0, app(ShipmentNotices::class)->lclPending());
        $this->assertSame(0, app(ShipmentNotices::class)->freeHandPending());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = [], bool $departed = true, int $goodsType = 20): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'dteCadastro' => '2026-01-01', 'chegada_prevista' => '2026-11-20',
        ], ...$attributes]);
        DB::table('mercadoria')->insert(['embarque_id' => $id, 'tipo_container_id' => $goodsType]);
        $departed && DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
    }
}
