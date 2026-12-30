<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\FreightInvoice\RequestAgentInvoice;
use App\Enums\Notice;
use App\Models\AlertaInvoiceAgente;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AgentInvoiceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 08:00:00');
        Storage::fake('tracking_uploads');
        DB::table('pessoa')->insert([['pessoa_id' => 1, 'nome' => 'Cliente SA'], ['pessoa_id' => 2, 'nome' => 'Shipper GmbH'], ['pessoa_id' => 70, 'nome' => 'AGENT']]);
        DB::table('paises')->insert(['paises_id' => 9, 'nome' => 'Alemanha']);
        DB::table('porto')->insert(['porto_id' => 5, 'nome' => 'Hamburgo', 'ref_pais' => 9]);
        DB::table('regra_despesa_cobranca_item')->insert(['despesa_id' => 100, 'regra_despesa_cobranca_id' => 4]);
    }

    public function test_asks_the_origin_agent_contacts_once_a_day_and_records_the_sending(): void
    {
        $this->booking(10);
        $this->contact('Ana', 'ANA@agente.de');
        $this->contact('Bob', 'bob@agente.de', port: 5, operation: 'a', modal: 'b');
        $this->contact('Repetida', 'ana@agente.de');
        $this->contact('Outro porto', 'porto@agente.de', port: 6);
        $this->contact('Só exportação', 'expo@agente.de', operation: 'e');
        $this->contact('Só aéreo', 'air@agente.de', modal: 'a');
        $this->contact('Não autorizado', 'no@agente.de', authorized: 0);
        $removed = $this->contact('Removida', 'removed@agente.de');
        DB::table('embarque_agente_contato_excluido')->insert(['embarque_id' => 10, 'agente_contato_id' => $removed]);

        $this->assertSame(1, app(RequestAgentInvoice::class)());

        $alert = AlertaInvoiceAgente::query()->sole();
        $this->assertSame(['DMF Logistics: Freight Invoice request | BKG10 | HBL HBL10'], $this->sentSubjects()->all());
        $this->assertSame(['ana@agente.de', 'bob@agente.de'], $this->sentRecipients());
        $this->assertSame([], $this->sentRecipients('cc'));
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients('replyTo'));
        $this->assertStringContainsString('Dear Ana, Bob,', $this->sentHtml());
        $this->assertStringContainsString(route('freight-invoice.show', $alert->token), $this->sentHtml());
        $this->assertStringContainsString('<font face="Arial">Shipper GmbH</font>', $this->sentHtml());
        $this->assertStringContainsString('<font face="Arial">Hamburgo (Alemanha)</font>', $this->sentHtml());
        $this->assertStringContainsString('<font face="Arial">PA, PP</font>', $this->sentHtml());
        $this->assertSame([1, '2026-11-30 08:00:00'], [(int) $alert->envios, $alert->ultimo_envio_em]);

        $this->assertSame(0, app(RequestAgentInvoice::class)());
    }

    public function test_the_switch_on_the_notices_screen_stops_the_requests(): void
    {
        $this->booking(10);
        $this->contact('Ana', 'ana@agente.de');
        DB::table('notice_settings')->insert(['notice' => Notice::AgentFreightInvoice->value, 'enabled' => false]);

        $this->assertSame(0, app(RequestAgentInvoice::class)());
    }

    public function test_the_link_stores_the_invoice_tells_the_import_team_and_accepts_only_one_file(): void
    {
        $this->booking(10);
        DB::table('alerta_invoice_agente')->insert(['embarque_id' => 10, 'token' => 'abc', 'envios' => 1, 'created_at' => '2026-11-30 08:00:00']);

        $this->get('freight-invoice/abc')->assertOk()->assertSee('BKG10')->assertSee('Shipper GmbH')->assertSee('Upload freight invoice');

        $this->post('freight-invoice/abc', ['arquivo' => UploadedFile::fake()->create('my invoice.PDF', 10)])->assertRedirect('freight-invoice/abc');
        $this->post('freight-invoice/abc', ['arquivo' => UploadedFile::fake()->create('other.pdf', 10)]);

        $document = DB::table('emb_embarque_files as e')->join('cmn_files as f', 'f.id', '=', 'e.ref_file')->where('ref_file_type', 24)->sole();
        $this->assertSame(['emb_BKG10_my_invoice.pdf', 'Freight Invoice enviada pelo agente de origem', null, null], [$document->name, $document->subject, $document->ctr_instr, $document->created_by]);
        Storage::disk('tracking_uploads')->assertExists('docs_emb/emb_BKG10_my_invoice.pdf');
        $this->assertSame(['Freight Invoice recebida do agente | BKG10'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->get('freight-invoice/abc')->assertSee('has been received');
    }

    private function booking(int $id, array $attributes = [], array $files = [1], array $billing = ['p', 'a']): void
    {
        DB::table('embarque')->insert([
            'embarque_id' => $id, 'booking' => "BKG{$id}", 'house_bl' => "HBL{$id}", 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n',
            'cliente_id' => 1, 'pessoa_id_cliente' => 2, 'pessoa_id_representante' => 70, 'porto_origem_id' => 5,
            ...$attributes,
        ]);

        foreach ($files as $type) {
            DB::table('emb_embarque_files')->insert(['ref_embarque' => $id, 'ref_file' => 1, 'ref_file_type' => $type]);
        }

        foreach ($billing as $code) {
            DB::table('fin_expenses_values')->insert(['ref_embarque' => $id, 'ref_expense' => 100, 'billing' => $code]);
        }
    }

    private function contact(string $name, string $email, ?int $port = null, string $operation = 'i', string $modal = 'm', int $authorized = 1): int
    {
        return DB::table('agente_contato')->insertGetId(['ref_pessoa' => 70, 'name' => $name, 'email' => $email, 'porto_id' => $port, 'operacao' => $operation, 'modal' => $modal, 'autorizado' => $authorized, 'created_at' => '2026-01-01']);
    }
}
