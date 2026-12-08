<?php

namespace Tests\Feature\Actions\Cobranca\Notices;

use App\Actions\Cobranca\Notices\PendingTakersNotice;
use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class PendingTakersNoticeTest extends TestCase
{
    use LegacySchema;

    public function test_emails_the_ticket_inbox_the_takers_with_pending_registry_in_the_next_five_days(): void
    {
        $this->travelTo('2026-11-02 08:00:00');
        $this->booking('2026-11-07');
        $this->booking('2026-11-09');

        $listed = app(PendingTakersNotice::class)();

        $this->assertSame(1, $listed);
        $this->assertSame(['DMF Logistics: tomadores com pendência de cadastro - 02/11/2026'], $this->sentSubjects()->all());
        $this->assertSame(['chamado@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('<table border="1" cellpadding="6" cellspacing="0"><tr><td bgcolor="#7e0001"><font face="Arial" color="white">Nome</font></td><td bgcolor="#7e0001"><font face="Arial" color="white">CNPJ</font></td><td bgcolor="#7e0001"><font face="Arial" color="white">Pendências</font></td></tr>', $this->sentHtml());
    }

    public function test_the_columns_chosen_on_the_email_page_build_the_table(): void
    {
        $this->travelTo('2026-11-02 08:00:00');
        $this->booking('2026-11-07');
        app(UpdateNoticeSetting::class)(Notice::PendingTakers, ['columns' => [['field' => 'cnpj', 'label' => 'Documento']]]);

        app(PendingTakersNotice::class)();

        $this->assertStringContainsString('<td bgcolor="#7e0001"><font face="Arial" color="white">Documento</font></td></tr><tr><td>', $this->sentHtml());
        $this->assertStringNotContainsString('>Nome<', $this->sentHtml());
    }

    public function test_sends_nothing_when_no_taker_is_pending(): void
    {
        $this->travelTo('2026-11-02 08:00:00');
        $this->booking('2026-11-20');

        $listed = app(PendingTakersNotice::class)();

        $this->assertSame(0, $listed);
        $this->assertSame([], $this->sentSubjects()->all());
    }

    private function booking(string $departure): void
    {
        $id = DB::table('embarque')->insertGetId(['impor_expor' => 'e', 'saida_prevista' => $departure, 'finalizado' => 'a']);
        DB::table('bl')->insert(['embarque_id' => $id, 'shipper' => 'CNPJ 11.222.333/0001-81']);
    }
}
