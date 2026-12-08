<?php

namespace Tests\Feature\Actions\Cobranca\Nfse;

use App\Actions\Cobranca\Nfse\NfseApi;
use App\Actions\Cobranca\Nfse\SendAuthorizationEmail;
use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Alert;
use App\Models\FinCharges;
use App\Models\FinChargesNfse;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SendAuthorizationEmailTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    private function nfses(int $count): array
    {
        config(['services.nfse.url' => 'https://nfse.local', 'services.nfse.token' => 'x']);
        $api = $this->mock(NfseApi::class);
        $api->shouldReceive('xml', 'pdf')->andReturnUsing(fn () => ['ok' => true, 'raw' => '%PDF-x']);

        DB::table('pessoa')->insert(['pessoa_id' => 5, 'nome' => 'Cliente <A>', 'razao_social' => '']);
        DB::table('fin_contato_cobranca')->insert(['ref_pessoa' => 5, 'email' => 'cliente@exemplo.com', 'descr' => 'Contato', 'created_by' => 1, 'created_at' => now()]);
        $this->charge(booking: ['cliente_id' => 5, 'invoice' => 'INV1']);

        return collect(range(1, $count))->map(fn ($n) => FinChargesNfse::find(DB::table('fin_charges_nfse')->insertGetId([
            'ref_charge' => 1, 'id_externo' => "BKG10-{$n}", 'nfse_uuid' => "uuid-{$n}", 'status' => 'autorizada', 'chave_acesso' => "CHAVE{$n}", 'valor_servicos' => 1000,
        ])))->all();
    }

    public function test_the_authorized_nfse_goes_to_collection_and_the_client_with_the_notes_and_the_files(): void
    {
        $nfses = $this->nfses(1);

        $this->assertTrue(app(SendAuthorizationEmail::class)->send(FinCharges::find(1), $nfses));

        $this->assertSame(['DMF Logistics: NFS-e Autorizada: BKG10 - INV1 - Cliente <A>'], $this->sentSubjects()->all());
        $this->assertEqualsCanonicalizing(['cobranca@dmflog.com.br', 'cliente@exemplo.com'], $this->sentRecipients());
        $html = $this->sentHtml();
        $this->assertStringContainsString('Segue a NFS-e autorizada referente ao pagamento do processo abaixo.', $html);
        $this->assertStringContainsString('Chave de acesso: <strong>CHAVE1</strong>', $html);
        $this->assertStringContainsString('Valor: <strong>R$ 1.000,00</strong>', $html);
        $this->assertStringContainsString('O XML e o PDF DANFSe da nota seguem em anexo.', $html);
    }

    public function test_several_notes_use_the_plural_and_the_text_saved_on_the_email_page_wins(): void
    {
        $nfses = $this->nfses(2);
        app(UpdateNoticeSetting::class)(Alert::NfseAuthorized, ['subject' => 'NFS-e{{s}} {{reserva}}', 'body' => '<p>{{introducao}}</p>{{anexos}}']);

        app(SendAuthorizationEmail::class)->send(FinCharges::find(1), $nfses);

        $this->assertSame(['NFS-es BKG10'], $this->sentSubjects()->all());
        $this->assertSame('<p>Seguem as NFS-e autorizadas referentes ao pagamento do processo abaixo.</p>Os XMLs e os PDFs DANFSe das notas seguem em anexo.', $this->sentHtml());
    }
}
