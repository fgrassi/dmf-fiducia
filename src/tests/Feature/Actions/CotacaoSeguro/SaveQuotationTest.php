<?php

namespace Tests\Feature\Actions\CotacaoSeguro;

use App\Actions\CotacaoSeguro\QuotationPdf;
use App\Actions\CotacaoSeguro\SaveQuotation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class SaveQuotationTest extends TestCase
{
    use LegacySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana Souza', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));
        DB::table('cotacao_booking')->insert(['sequencia' => 41]);
    }

    public function test_the_pdf_moves_long_notes_to_a_new_page(): void
    {
        $short = app(SaveQuotation::class)($this->data(['cobertura' => 40.8, 'cobertura_despesa' => 41.88]), $this->user);
        $long = app(SaveQuotation::class)($this->data(['observacao' => str_repeat("Linha de observação\n", 60)]), $this->user);

        $this->assertSame(1, app(QuotationPdf::class)->render($short)->getNumPages());
        $this->assertGreaterThan(1, app(QuotationPdf::class)->render($long)->getNumPages());
    }

    /** @return array<string, mixed> */
    private function data(array $overrides = []): array
    {
        DB::table('pessoa')->insertOrIgnore([['pessoa_id' => 1, 'nome' => 'Cliente'], ['pessoa_id' => 2, 'nome' => 'Outro']]);
        DB::table('porto')->insertOrIgnore([['porto_id' => 1, 'nome' => 'Shanghai'], ['porto_id' => 2, 'nome' => 'Rio Grande']]);
        DB::table('cmn_currencies')->insertOrIgnore(['id' => 1, 'name' => 'Dólar', 'symbol' => 'USD']);

        return [
            'pessoa_id' => 1, 'vendedor_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 2, 'moeda_id' => 1,
            'valor_fob' => 10000, 'valor_frete' => 2000, 'despesas' => 1200, 'garantia' => 'a', 'tipo_transporte' => 'm',
            ...$overrides,
        ];
    }
}
