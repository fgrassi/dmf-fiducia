<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Reserva\ExportTrackingControl;
use App\Filament\Pages\Reserva\ImportTrackingControl;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class TrackingControlPagesTest extends TestCase
{
    use LegacySchema;

    private function user(string $credentials): User
    {
        return User::forceCreate(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);
    }

    public function test_pages_need_the_booking_credential(): void
    {
        $this->actingAs($this->user('financial'));
        $this->get(ImportTrackingControl::getUrl())->assertForbidden();
        $this->get(ExportTrackingControl::getUrl())->assertForbidden();

        $this->actingAs($this->user('booking'));
        $this->get(ImportTrackingControl::getUrl())->assertOk();
        $this->get(ExportTrackingControl::getUrl())->assertOk();
    }

    public function test_import_table_lists_the_bookings_and_searches_by_container(): void
    {
        $this->actingAs($this->user('booking'));
        foreach (['IMP1' => 'AAA1', 'IMP2' => 'BBB2'] as $booking => $container) {
            $id = DB::table('embarque')->insertGetId(['booking' => $booking, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n']);
            DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
            $bl = DB::table('bl')->insertGetId(['embarque_id' => $id]);
            DB::table('container')->insert(['bl_id' => $bl, 'numero' => $container]);
        }

        Livewire::test(ImportTrackingControl::class)
            ->assertSee('IMP1')
            ->assertSee('IMP2')
            ->searchTable('BBB2')
            ->assertSee('IMP2')
            ->assertDontSee('IMP1');
    }

    public function test_portal_column_shows_the_unread_events_of_the_carrier_and_links_to_the_tracking_tab(): void
    {
        $this->actingAs($this->user('booking'));
        $integrated = DB::table('armador')->insertGetId(['nome' => 'Maersk', 'scac' => 'MAEU', 'integracao_portal' => 1]);
        $other = DB::table('armador')->insertGetId(['nome' => 'Outro', 'integracao_portal' => 0]);
        $withNews = DB::table('embarque')->insertGetId(['booking' => 'NEWS', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'armador_id' => $integrated, 'integracao_portal_enviado' => 1]);
        $notSent = DB::table('embarque')->insertGetId(['booking' => 'WAIT', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'armador_id' => $integrated]);
        $blocked = DB::table('embarque')->insertGetId(['booking' => 'BLOCK', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'armador_id' => $other]);
        foreach ([$withNews, $notSent, $blocked] as $id) {
            DB::table('departure_confirmation')->insert(['ref_embarque' => $id, 'created_by' => 1]);
        }
        DB::table('integracao_portal_evento')->insert([
            ['embarque_id' => $withNews, 'deduplication_key' => 'a', 'payload' => json_encode(['eventType' => 'EQUIPMENT', 'eventCode' => 'GTIN']), 'lido' => 0],
            ['embarque_id' => $withNews, 'deduplication_key' => 'b', 'payload' => json_encode(['eventType' => 'EQUIPMENT', 'eventCode' => 'GTOT']), 'lido' => 1],
            ['embarque_id' => $withNews, 'deduplication_key' => 'c', 'payload' => json_encode(['eventType' => 'SHIPMENT', 'eventCode' => 'ISSU']), 'lido' => 0],
        ]);

        Livewire::test(ImportTrackingControl::class)
            ->assertSee('1 não lida(s)')
            ->assertSee('Consulta não enviada')
            ->assertSee('Sem integração')
            ->assertSee('relation=');
    }
}
