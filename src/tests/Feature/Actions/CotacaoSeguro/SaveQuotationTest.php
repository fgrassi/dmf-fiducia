<?php

namespace Tests\Feature\Actions\CotacaoSeguro;

use App\Actions\CotacaoSeguro\DuplicateQuotation;
use App\Actions\CotacaoSeguro\InsuranceCalculator;
use App\Actions\CotacaoSeguro\QuotationPdf;
use App\Actions\CotacaoSeguro\SaveQuotation;
use App\Models\User;
use DomainException;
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

    public function test_a_new_quotation_gets_the_seg_reference_and_blank_coverages_are_null(): void
    {
        $quotation = app(SaveQuotation::class)($this->data(['cobertura' => '', 'cobertura_despesa' => 41.88, 'custo_seguro' => 11.88]), $this->user);

        $this->assertSame('SEGAS42-'.now()->format('y'), $quotation->referencia);
        $this->assertSame($this->user->getKey(), (int) $quotation->created_by);
        $this->assertNull($quotation->cobertura);
        $this->assertSame([41.88, 11.88], [$quotation->cobertura_despesa, $quotation->custo_seguro]);
    }

    public function test_an_update_keeps_the_reference_and_the_cost_when_no_cost_is_sent(): void
    {
        $quotation = app(SaveQuotation::class)($this->data(['custo_seguro' => 11.88]), $this->user);

        app(SaveQuotation::class)($this->data(['mercadoria' => 'Peças', 'custo_seguro' => 0]), $this->user, $quotation);

        $quotation->refresh();
        $this->assertSame(['SEGAS42-'.now()->format('y'), 'Peças', 11.88], [$quotation->referencia, $quotation->mercadoria, $quotation->custo_seguro]);
    }

    public function test_a_blacklisted_client_or_a_missing_value_is_refused(): void
    {
        $data = $this->data();
        DB::table('pessoa')->where('pessoa_id', 1)->update(['ctr_blacklist' => 1]);

        $this->assertRefused('O cliente selecionado está na blacklist do sistema!', $data);
        $this->assertRefused('É necessário informar o Valor FOB!', $this->data(['pessoa_id' => 2, 'valor_fob' => null]));
        $this->assertDatabaseCount('cotacao_seguro', 0);
    }

    public function test_the_copy_has_a_new_reference_and_author(): void
    {
        $quotation = app(SaveQuotation::class)($this->data(['cobertura' => 40.8]), $this->user);
        $bia = User::find(DB::table('usuario')->insertGetId(['nome' => 'Bia Lima', 'login' => 'bia', 'senha' => 'x', 'status' => 1]));

        $copy = app(DuplicateQuotation::class)($quotation, $bia);

        $this->assertNotSame($quotation->getKey(), $copy->getKey());
        $this->assertSame(['SEGBL43-'.now()->format('y'), $bia->getKey(), 40.8], [$copy->referencia, (int) $copy->created_by, $copy->cobertura]);
    }

    public function test_the_calculator_raises_the_sale_to_the_minimum_profit(): void
    {
        $calculate = app(InsuranceCalculator::class);

        $this->assertSame(['despesas' => 1200.0, 'custo' => 11.88, 'venda' => 41.88, 'profit' => 30.0], $calculate(10000, 2000));
        $this->assertSame(['despesas' => 0.0, 'custo' => 10.8, 'venda' => 40.8, 'profit' => 30.0], $calculate(10000, 2000, false));
        $this->assertSame(['despesas' => 10000.0, 'custo' => 99.0, 'venda' => 165.0, 'profit' => 66.0], $calculate(100000, 0));
    }

    public function test_the_pdf_moves_long_notes_to_a_new_page(): void
    {
        $short = app(SaveQuotation::class)($this->data(['cobertura' => 40.8, 'cobertura_despesa' => 41.88]), $this->user);
        $long = app(SaveQuotation::class)($this->data(['observacao' => str_repeat("Linha de observação\n", 60)]), $this->user);

        $this->assertSame(1, app(QuotationPdf::class)->render($short)->getNumPages());
        $this->assertGreaterThan(1, app(QuotationPdf::class)->render($long)->getNumPages());
    }

    private function assertRefused(string $message, array $data): void
    {
        try {
            app(SaveQuotation::class)($data, $this->user);
            $this->fail("Esperava: {$message}");
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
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
