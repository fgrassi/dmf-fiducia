<?php

namespace Tests\Feature\Actions\AccountingCovers;

use App\Actions\AccountingCovers\GenerateCoverSummaries;
use App\Actions\AccountingCovers\SaveManualCover;
use App\Models\CapaProcessoArquivo;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ManualCoverActionsTest extends TestCase
{
    use LegacySchema;

    public function test_cron_generates_the_summary_of_archived_manual_covers(): void
    {
        DB::table('pessoa')->insert(['pessoa_id' => 5, 'nome' => 'Cliente SA']);
        $folder = CapaProcessoArquivo::create(['nome' => 'AGOSTO/2026', 'mes' => 8, 'ano' => 2026, 'status' => 0]);
        $archived = app(SaveManualCover::class)($this->data(['moeda_usd_eur' => 3, 'valor_usd_eur' => 10, 'valor_cotacao' => 5, 'payment_date' => '2026-08-10']));
        $archived->update(['capa_processo_arquivo_id' => $folder->getKey()]);
        app(SaveManualCover::class)($this->data());

        $this->assertSame(1, app(GenerateCoverSummaries::class)());

        $summary = DB::table('resumo_resultado')->first();
        $this->assertEquals([$archived->getKey(), null, 'AGOSTO/2026', (string) $archived->numero, 'Cliente SA', '2026-08-10', 0, 10, 150, 200], [
            $summary->capa_processo_manual_id, $summary->embarque_id, $summary->numero_capa, $summary->booking, $summary->cliente, $summary->data_pagamento, $summary->usd, $summary->euro, $summary->rs, $summary->resultado,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function data(array $attributes = []): array
    {
        return $attributes + ['cliente_id' => 5, 'moeda_id' => 1, 'ref_currency_br' => 1, 'ref_currency_sr' => 1, 'buying_rate' => 100, 'selling_rate' => 250, 'valor_cotacao' => 0, 'valor_usd_eur' => 0];
    }
}
