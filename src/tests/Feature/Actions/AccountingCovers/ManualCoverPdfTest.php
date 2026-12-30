<?php

namespace Tests\Feature\Actions\AccountingCovers;

use App\Actions\AccountingCovers\ManualCoverSheet;
use App\Models\CapaProcessoManual;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ManualCoverPdfTest extends TestCase
{
    use LegacySchema;

    public function test_sheet_converts_the_foreign_sides_and_shows_the_usd_eur_profit(): void
    {
        $cover = $this->cover(['ref_currency_br' => 1, 'ref_currency_sr' => 2, 'buying_rate' => 100, 'selling_rate' => 250, 'valor_cotacao' => 5, 'moeda_usd_eur' => 2, 'valor_usd_eur' => 10, 'nome_cliente' => '', 'payment_date' => '2026-03-10']);

        $sheet = app(ManualCoverSheet::class)($cover);

        $this->assertSame(
            ['Armazenagem', 'Cliente SA', 'MARÇO/2026', '7', 'R$ 100,00', 'R$ 1.250,00', 'R$ 1.150,00', 'US$ 10,00', 'R$ 50,00'],
            [$sheet['expense'], $sheet['client'], $sheet['month_year'], $sheet['number'], $sheet['cost'], $sheet['revenue'], $sheet['difference'], $sheet['foreign_profit'], $sheet['conversion']],
        );
    }

    /** @param  array<string, mixed>  $attributes */
    private function cover(array $attributes = []): CapaProcessoManual
    {
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => 2, 'name' => 'Dólar', 'symbol' => 'US$']]);
        DB::table('pessoa')->insert(['pessoa_id' => 5, 'nome' => 'Cliente SA']);
        DB::table('fin_expenses')->insert(['id' => 9, 'name' => 'Armazenagem']);

        return CapaProcessoManual::create($attributes + ['numero' => 7, 'cliente_id' => 5, 'ref_expense' => 9, 'moeda_id' => 2, 'ref_currency_br' => 1, 'ref_currency_sr' => 1]);
    }
}
