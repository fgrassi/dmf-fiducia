<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Notices\RegistrationNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class RegistrationNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-09 10:00:00');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente <A>']);
    }

    public function test_mercante_notice_lists_agents_whose_registration_expires_within_sixty_days(): void
    {
        DB::table('pessoa')->insert([
            ['pessoa_id' => 2, 'nome' => 'Agente Tarde', 'data_validade_mercante' => '2027-01-08'],
            ['pessoa_id' => 3, 'nome' => 'Agente Hoje', 'data_validade_mercante' => '2026-11-09'],
            ['pessoa_id' => 4, 'nome' => 'Agente Vencido', 'data_validade_mercante' => '2026-11-08'],
            ['pessoa_id' => 5, 'nome' => 'Agente Longe', 'data_validade_mercante' => '2027-01-09'],
        ]);

        $this->assertSame(2, app(RegistrationNotices::class)->mercanteValidity());
        $this->assertSame(['[Aviso] Validade de registro expirando - MERCANTE'], $this->sentSubjects()->all());
        $this->assertSame(['docimportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString("<td>Agente Hoje</td><td align='right'>09/11/2026</td></tr><tr><td>Agente Tarde</td>", $this->sentHtml());
        $this->assertStringNotContainsString('Vencido', $this->sentHtml());
        $this->assertStringNotContainsString('Longe', $this->sentHtml());
    }

    public function test_desired_eta_notice_lists_open_bookings_with_eta_more_than_three_days_after_the_desired_one(): void
    {
        DB::table('armador')->insert(['armador_id' => 5, 'nome' => 'HSUD']);
        $this->booking(1, 'GAP-4', ['chegada_prevista' => '2026-12-05', 'chegada_desejada' => '2026-12-01', 'saida_efetiva' => '2026-11-01', 'saida_prevista' => '2026-10-30', 'invoice' => 'INV1']);
        $this->booking(2, 'GAP-3', ['chegada_prevista' => '2026-12-04', 'chegada_desejada' => '2026-12-01']);
        $this->booking(3, 'EARLIER', ['chegada_prevista' => '2026-11-20', 'chegada_desejada' => '2026-12-01']);
        $this->booking(4, 'NO-DESIRED', ['chegada_prevista' => '2026-12-05']);
        $this->booking(5, 'ARRIVED', ['chegada_prevista' => '2026-12-05', 'chegada_desejada' => '2026-12-01', 'chegada_efetiva' => '2026-12-05']);
        $this->booking(6, 'CANCELED', ['chegada_prevista' => '2026-12-05', 'chegada_desejada' => '2026-12-01', 'finalizado' => 'c']);
        $this->booking(7, 'PLANNED-ETD', ['chegada_prevista' => '2026-12-10', 'chegada_desejada' => '2026-12-01', 'saida_prevista' => '2026-11-20']);

        $this->assertSame(2, app(RegistrationNotices::class)->desiredEtaMismatch());
        $this->assertSame(['Relação de Embarques com ETA Desejado discrepante (3 dias+)'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>Cliente &lt;A&gt;</td><td>GAP-4</td><td>INV1</td><td>HSUD</td><td align="center">01/11/2026 ✓</td><td align="center">05/12/2026</td><td align="center">01/12/2026</td>', $this->sentHtml());
        $this->assertStringContainsString('<td align="center">20/11/2026</td>', $this->sentHtml());
        foreach (['GAP-3', 'EARLIER', 'NO-DESIRED', 'ARRIVED', 'CANCELED'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
    }

    public function test_broker_notice_lists_brokers_without_contact_data_on_import_bookings_registered_today(): void
    {
        DB::table('despachante')->insert([
            ['despachante_id' => 1, 'nome' => 'Sem Contato', 'dados_contato' => null],
            ['despachante_id' => 2, 'nome' => 'Contato Vazio', 'dados_contato' => ''],
            ['despachante_id' => 3, 'nome' => 'Com Contato', 'dados_contato' => 'fone'],
            ['despachante_id' => 4, 'nome' => 'Reserva Antiga', 'dados_contato' => null],
            ['despachante_id' => 5, 'nome' => 'Reserva Exportacao', 'dados_contato' => null],
            ['despachante_id' => 6, 'nome' => 'Reserva Cancelada', 'dados_contato' => null],
        ]);
        $this->booking(1, 'A', ['despachante_dmf_id' => 1, 'dteCadastro' => '2026-11-09 08:00:00']);
        $this->booking(2, 'B', ['despachante_dmf_id' => 1, 'dteCadastro' => '2026-11-09 09:00:00']);
        $this->booking(3, 'C', ['despachante_dmf_id' => 2, 'dteCadastro' => '2026-11-09']);
        $this->booking(4, 'D', ['despachante_dmf_id' => 3, 'dteCadastro' => '2026-11-09']);
        $this->booking(5, 'E', ['despachante_dmf_id' => 4, 'dteCadastro' => '2026-11-08']);
        $this->booking(6, 'F', ['despachante_dmf_id' => 5, 'dteCadastro' => '2026-11-09', 'impor_expor' => 'e']);
        $this->booking(7, 'G', ['despachante_dmf_id' => 6, 'dteCadastro' => '2026-11-09', 'finalizado' => 'c']);

        $this->assertSame(2, app(RegistrationNotices::class)->brokerWithoutContact());
        $this->assertSame(['Despachante sem Dados de Contato'], $this->sentSubjects()->all());
        $this->assertSame(['imp2@dmflog.com.br', 'imp3@dmflog.com.br', 'imp4@dmflog.com.br', 'imp5@dmflog.com.br', 'diego@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<li>Contato Vazio</li><li>Sem Contato</li>', $this->sentHtml());
        foreach (['Com Contato', 'Reserva Antiga', 'Reserva Exportacao', 'Reserva Cancelada'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $this->sentHtml());
        }
    }

    public function test_mercante_missing_notice_sends_one_mail_per_broker_with_its_contacts(): void
    {
        DB::table('porto')->insert([['porto_id' => 1, 'nome' => 'Santos'], ['porto_id' => 2, 'nome' => 'Itajaí']]);
        DB::table('despachante')->insert([
            ['despachante_id' => 1, 'nome' => 'Despachante <Um>', 'email' => 'um@despachante.com'],
            ['despachante_id' => 2, 'nome' => 'Despachante Dois', 'email' => ''],
        ]);
        DB::table('despachante_contato')->insert([
            ['ref_despachante' => 1, 'name' => 'Ativo', 'email' => 'ativo@despachante.com', 'tipo' => 'd', 'status' => 1],
            ['ref_despachante' => 1, 'name' => 'Aguardando', 'email' => 'aguardando@despachante.com', 'tipo' => 'd', 'status' => 0],
            ['ref_despachante' => 1, 'name' => 'Outro tipo', 'email' => 'outro@despachante.com', 'tipo' => 'x', 'status' => 1],
        ]);
        $this->booking(1, 'B-SANTOS', ['despachante_dmf_id' => 1, 'porto_destino_id' => 1, 'chegada_prevista' => '2026-11-15']);
        $this->booking(2, 'B-ITAJAI', ['despachante_dmf_id' => 1, 'porto_destino_id' => 2, 'chegada_prevista' => '2026-11-12', 'ce_mercante' => '']);
        $this->booking(3, 'B-DOIS', ['despachante_dmf_id' => 2, 'porto_destino_id' => 1, 'chegada_prevista' => '2026-11-19']);
        $this->booking(4, 'B-SEM', ['porto_destino_id' => 1, 'chegada_prevista' => '2026-11-09']);
        $this->booking(5, 'HAS-CE', ['despachante_dmf_id' => 1, 'chegada_prevista' => '2026-11-15', 'ce_mercante' => '123']);
        $this->booking(6, 'FAR', ['despachante_dmf_id' => 1, 'chegada_prevista' => '2026-11-20']);
        $this->booking(7, 'PAST', ['despachante_dmf_id' => 1, 'chegada_prevista' => '2026-11-08']);
        $this->booking(8, 'AIR', ['despachante_dmf_id' => 1, 'chegada_prevista' => '2026-11-15', 'tipo_embarque' => 'a']);
        DB::table('transborda')->insert([
            ['embarque_id' => 1, 'data_reg' => '2026-11-03', 'descr' => 'Gate in'],
            ['embarque_id' => 1, 'data_reg' => '2026-11-07', 'descr' => 'INFORMAMOS QUE O CE MERCANTE REFERENTE AO EMBARQUE X'],
        ]);

        $this->assertSame(4, app(RegistrationNotices::class)->mercanteMissing());
        $this->assertSame([
            'DMF Logistics: Relação de Reservas sem Mercante - Despachante não definido',
            'DMF Logistics: Relação de Reservas sem Mercante - Despachante <Um>',
            'DMF Logistics: Relação de Reservas sem Mercante - Despachante Dois',
        ], $this->sentSubjects()->all());
        $this->assertSame(['docimportacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<td>Santos</td><td>B-SEM</td><td>09/11/2026</td><td></td>', $this->sentHtml());
        $this->assertStringContainsString('<td>Santos</td><td>B-SANTOS</td><td>15/11/2026</td><td>03/11/2026</td></tr><tr><td>Itajaí</td><td>B-ITAJAI</td><td>12/11/2026</td><td></td>', $this->sentHtml());
        foreach (['HAS-CE', 'FAR', 'PAST', 'AIR'] as $excluded) {
            $this->assertStringNotContainsString(">{$excluded}<", $this->sentHtml());
        }
        $brokerMail = Mail::mailer('array')->getSymfonyTransport()->messages()->get(1)->getOriginalMessage();
        $this->assertSame(['docimportacao@dmflog.com.br', 'um@despachante.com', 'ativo@despachante.com'], array_map(fn ($address) => $address->getAddress(), $brokerMail->getTo()));
    }

    public function test_sends_nothing_when_there_is_nothing_to_list(): void
    {
        $this->assertSame(0, app(RegistrationNotices::class)->mercanteMissing());
        $this->assertSame(0, app(RegistrationNotices::class)->mercanteValidity());
        $this->assertSame(0, app(RegistrationNotices::class)->desiredEtaMismatch());
        $this->assertSame(0, app(RegistrationNotices::class)->brokerWithoutContact());
        $this->assertSame([], $this->sentSubjects()->all());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(int $id, string $booking, array $attributes = []): void
    {
        DB::table('embarque')->insert([...[
            'embarque_id' => $id, 'booking' => $booking, 'cliente_id' => 1, 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', 'armador_id' => 5,
            'dteCadastro' => '2026-01-01',
        ], ...$attributes]);
    }
}
