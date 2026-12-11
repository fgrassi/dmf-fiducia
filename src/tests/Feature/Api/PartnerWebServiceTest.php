<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PartnerWebServiceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.partners.bee_logistics_token' => 'bee-secret', 'services.partners.mc_logistics_token' => 'mc-secret', 'services.partners.power_trade_token' => 'pt-secret']);
        $this->travelTo('2026-12-03 10:00:00');
    }

    public function test_endpoints_refuse_without_a_configured_token_and_with_a_wrong_one(): void
    {
        $this->getJson('/api/cron/wsMcLogistics?token=mc-secret')->assertOk();
        $this->getJson('/api/cron/wsMcLogistics?token=wrong')->assertUnauthorized();
        $this->getJson('/api/cron/wsMcLogistics')->assertUnauthorized();
        $this->withToken('mc-secret')->getJson('/api/cron/wsMcLogistics')->assertOk();

        config(['services.partners.mc_logistics_token' => '']);
        $this->getJson('/api/cron/wsMcLogistics?token=')->assertStatus(503);
    }

    public function test_mc_logistics_lists_the_representative_shipments_with_bls_containers_and_notes(): void
    {
        DB::table('paises')->insert(['paises_id' => 1, 'nome' => 'Brasil']);
        DB::table('porto')->insert(['porto_id' => 1, 'nome' => 'Santos', 'uncode' => 'BRSSZ', 'ref_pais' => 1]);
        $this->shipment(1, 43, ['bl' => 'HBL-1', 'status' => 'aprovado', 'rnc' => '12.345-6']);
        $this->shipment(2, 43, ['bl' => 'OPEN-BL', 'status' => 'aberto']);
        $this->shipment(3, 12440, ['bl' => 'OTHER-REP', 'status' => 'aprovado']);
        $this->shipment(4, 43, ['bl' => 'CANCELED', 'status' => 'aprovado'], ['finalizado' => 'c']);
        DB::table('container')->insert(['bl_id' => 1, 'tipo_container_id' => 1, 'numero' => 'MSKU1234567', 'gross_weight' => '25.756,121', 'net_weight' => '22.883,040', 'volume' => '51,330', 'tara' => '3700', 'seals_n1' => 'S1']);
        DB::table('cmn_files')->insert([['id' => 1, 'uid' => sha1('1'), 'name' => 'emb_mbl.pdf'], ['id' => 2, 'uid' => sha1('2'), 'name' => 'DN-1']]);
        DB::table('emb_embarque_files')->insert(['id' => 1, 'ref_embarque' => 1, 'ref_file' => 1, 'ref_file_type' => 3]);
        DB::table('cmn_currencies')->insert(['id' => 1, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('fin_expenses_unities')->insert(['id' => 2, 'name' => 'Container', 'acronym' => 'CNT']);
        DB::table('fin_expenses')->insert(['id' => 10, 'name' => 'THC', 'ref_unity' => 2]);
        DB::table('fin_expenses_values')->insert(['id' => 1, 'ref_embarque' => 1, 'ref_expense' => 10, 'buying_rate' => 100, 'selling_rate' => 150]);
        DB::table('mercadoria')->insert(['embarque_id' => 1, 'quantidade' => 2, 'tipo_container_id' => 1]);
        DB::table('fin_debit_notes')->insert(['id' => 1, 'ref_embarque' => 1, 'ref_file' => 2, 'name' => 'DN-1', 'status' => 1, 'ref_agente' => 43, 'moeda_id' => 1, 'dolar_rate' => 5.1, 'gross_profit' => 100, 'due_to_dmf' => 50, 'handling' => 10, 'origin_comission' => 5, 'due_to_shipper_agent' => 1, 'exw_expenses' => 2, 'created_at' => '2026-12-01', 'created_by' => 1]);
        DB::table('fin_debit_note_items')->insert(['ref_debit_note' => 1, 'ref_expense' => 1]);

        $response = $this->getJson('/api/cron/wsMcLogistics?token=mc-secret')->assertOk();

        $this->assertCount(1, $response->json());
        $shipment = $response->json(0);
        $this->assertSame('B-1', $shipment['embarque']['booking']);
        $this->assertSame('Santos (Brasil)', $shipment['poo']);
        $this->assertSame('HBL-1', $shipment['bl'][0]['hbl']);
        $this->assertSame('123456', $shipment['bl'][0]['rnc']);
        $this->assertSame('25756.121', $shipment['bl'][0]['containers'][0]['gross_weight']);
        $this->assertSame('51.330', $shipment['bl'][0]['containers'][0]['volume']);
        $this->assertSame('DN-1', $shipment['bl'][0]['debit_note_number']);
        $this->assertSame('USD', $shipment['bl'][0]['debit_note_currency']);
        $this->assertEquals(200, $shipment['bl'][0]['debit_note_total_debit']);
        $this->assertEquals(300, $shipment['bl'][0]['debit_note_total_credit']);
        $this->assertEquals(68, $shipment['bl'][0]['debit_note_total_due_to_dmf']);
        $this->assertEquals(0, $shipment['bl'][0]['debit_note_comission']);
        $this->assertStringContainsString('signature=', $shipment['embarque']['mbl_file_url'][0]);
        $this->assertSame(['emb_mbl.pdf'], $shipment['embarque']['mbl_file_name']);

        $bee = $this->getJson('/api/cron/wsBeeLogistics?token=bee-secret')->json();
        $this->assertSame('B-3', $bee[0]['embarque']['booking']);
        $this->assertSame('12.345-6', $this->shipmentRnc(1));
    }

    public function test_signed_file_links_only_serve_the_files_of_the_representative_that_asked(): void
    {
        Storage::fake('tracking_uploads');
        Storage::disk('tracking_uploads')->put('docs_emb/emb_mbl.pdf', 'PDF-MBL');
        Storage::disk('tracking_uploads')->put('debitNotes/DN-1.pdf', 'PDF-DN');
        DB::table('paises')->insert(['paises_id' => 1, 'nome' => 'Brasil']);
        DB::table('porto')->insert(['porto_id' => 1, 'nome' => 'Santos', 'uncode' => 'BRSSZ', 'ref_pais' => 1]);
        $this->shipment(1, 43, ['bl' => 'HBL-1', 'status' => 'aprovado']);
        $this->shipment(2, 43, ['bl' => 'HBL-2', 'status' => 'aprovado'], ['finalizado' => 'c']);
        DB::table('cmn_files')->insert([['id' => 1, 'uid' => 'u1', 'name' => 'emb_mbl.pdf'], ['id' => 2, 'uid' => 'u2', 'name' => 'DN-1'], ['id' => 3, 'uid' => 'u3', 'name' => 'secret.pdf'], ['id' => 4, 'uid' => 'u4', 'name' => 'canceled.pdf']]);
        DB::table('emb_embarque_files')->insert([['id' => 1, 'ref_embarque' => 1, 'ref_file' => 1, 'ref_file_type' => 3], ['id' => 2, 'ref_embarque' => 1, 'ref_file' => 3, 'ref_file_type' => 9], ['id' => 3, 'ref_embarque' => 2, 'ref_file' => 4, 'ref_file_type' => 3]]);
        DB::table('fin_debit_notes')->insert(['id' => 1, 'ref_embarque' => 1, 'ref_file' => 2, 'name' => 'DN-1', 'status' => 1, 'ref_agente' => 43, 'created_at' => '2026-12-01', 'created_by' => 1]);

        $this->get(URL::temporarySignedRoute('partners.booking-file', now()->addDay(), ['uid' => 'u1', 'rep' => 43]))->assertOk()->assertDownload('emb_mbl.pdf');
        $this->get(URL::temporarySignedRoute('partners.debit-note', now()->addDay(), ['uid' => 'u2', 'rep' => 43]))->assertOk()->assertDownload('DN-1.pdf');
        $this->get(URL::temporarySignedRoute('partners.booking-file', now()->addDay(), ['uid' => 'u1', 'rep' => 12440]))->assertNotFound();
        $this->get(URL::temporarySignedRoute('partners.booking-file', now()->addDay(), ['uid' => 'u3', 'rep' => 43]))->assertNotFound();
        $this->get(URL::temporarySignedRoute('partners.booking-file', now()->addDay(), ['uid' => 'u4', 'rep' => 43]))->assertNotFound();
        $this->get(URL::temporarySignedRoute('partners.booking-file', now()->subMinute(), ['uid' => 'u1', 'rep' => 43]))->assertForbidden();
        $this->get(route('partners.booking-file', ['uid' => 'u1', 'rep' => 43]))->assertForbidden();
    }

    public function test_power_trade_lists_the_events_of_the_day_of_its_imports(): void
    {
        DB::table('embarque')->insert([
            ['embarque_id' => 1, 'booking' => 'OPEN', 'invoice' => 'INV-OPEN', 'pessoa_id_importador' => 15411, 'finalizado' => 'n', 'impor_expor' => 'i', 'tipo_embarque' => 'm'],
            ['embarque_id' => 2, 'booking' => 'DONE', 'invoice' => 'INV-DONE', 'pessoa_id_importador' => 15411, 'finalizado' => 's', 'impor_expor' => 'i', 'tipo_embarque' => 'm'],
            ['embarque_id' => 3, 'booking' => 'OTHER', 'invoice' => 'INV-OTHER', 'pessoa_id_importador' => 1, 'finalizado' => 'n', 'impor_expor' => 'i', 'tipo_embarque' => 'm'],
        ]);
        DB::table('rastreamento')->insert([
            ['ref_embarque' => 1, 'assunto' => 'Status', 'historico' => 'Navio saiu', 'evento' => 'n', 'created_at' => '2026-12-02', 'created_by' => 1],
            ['ref_embarque' => 1, 'assunto' => 'Antigo', 'historico' => 'x', 'evento' => 'n', 'created_at' => '2026-12-01', 'created_by' => 1],
            ['ref_embarque' => 3, 'assunto' => 'Outro', 'historico' => 'x', 'evento' => 'n', 'created_at' => '2026-12-02', 'created_by' => 1],
        ]);
        DB::table('transborda')->insert([
            ['embarque_id' => 1, 'descr' => 'Embarcou', 'data_reg' => '2026-12-02', 'dteEmbarque' => '2026-12-01', 'ref_frase_transborda' => 82],
            ['embarque_id' => 2, 'descr' => 'Chegou', 'data_reg' => '2026-12-02', 'dteEmbarque' => null, 'ref_frase_transborda' => 33],
            ['embarque_id' => 1, 'descr' => 'Chegou antes da hora', 'data_reg' => '2026-12-02', 'dteEmbarque' => null, 'ref_frase_transborda' => 33],
        ]);

        $events = $this->getJson('/api/cron/wsPowerTrade?token=pt-secret')->assertOk()->json();

        $this->assertSame([
            ['referencia' => 'INV-OPEN', 'data' => '2026-12-02', 'descricao' => 'Status', 'info' => 'Navio saiu'],
            ['referencia' => 'INV-OPEN', 'data' => '2026-12-01', 'descricao' => 'Confirmação de Embarque', 'info' => 'Embarcou'],
            ['referencia' => 'INV-DONE', 'data' => '2026-12-02', 'descricao' => 'Confirmação de Chegada', 'info' => 'Chegou'],
        ], $events);
        $this->assertCount(0, $this->getJson('/api/cron/wsPowerTrade?token=pt-secret&data=2026-11-20')->json());
    }

    /**
     * @param  array<string, mixed>  $bl
     * @param  array<string, mixed>  $booking
     */
    private function shipment(int $id, int $representative, array $bl, array $booking = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => "B-{$id}", 'invoice' => "I-{$id}", 'pessoa_id_representante' => $representative, 'porto_origem_id' => 1, 'finalizado' => 'n', 'impor_expor' => 'i', 'tipo_embarque' => 'm',
            'dteCadastro' => '2026-12-0'.$id,
        ], ...$booking]);
        DB::table('bl')->insert(['bl_id' => $id, 'embarque_id' => $id, ...$bl]);
    }

    private function shipmentRnc(int $blId): string
    {
        return (string) DB::table('bl')->where('bl_id', $blId)->value('rnc');
    }
}
