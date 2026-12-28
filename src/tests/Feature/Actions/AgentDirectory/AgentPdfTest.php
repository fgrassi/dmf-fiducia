<?php

namespace Tests\Feature\Actions\AgentDirectory;

use App\Actions\AgentDirectory\AgentPdf;
use App\Models\Pessoa;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AgentPdfTest extends TestCase
{
    use LegacySchema;

    public function test_pdf_has_the_footer_of_the_legacy(): void
    {
        $agent = Pessoa::find(DB::table('pessoa')->insertGetId(['nome' => 'Agente Chile'], 'pessoa_id'));

        $pdf = app(AgentPdf::class)->render($agent);
        $pdf->setCompression(false);
        $text = $pdf->Output('', 'S');

        $this->assertStringContainsString('www.dmflog.com.br', $text);
    }
}
