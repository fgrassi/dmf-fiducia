<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\FreightSpread;
use App\Models\CotacaoImpo;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class FreightSpreadTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private CotacaoImpo $record;

    private int $freight;

    private int $defaultRate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert(['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']);
        $this->record = $this->quotation();
        $this->container($this->equipment, 2);

        $this->freight = $this->expense('Ocean Freight');
        $rule = DB::table('regra_despesa_cobranca')->insertGetId(['nome' => 'Ocean Freight', 'tipo_embarque' => 'm', 'impor_expor' => 'i']);
        DB::table('regra_despesa_cobranca_item')->insert(['regra_despesa_cobranca_id' => $rule, 'despesa_id' => $this->freight]);

        $carrierRate = DB::table('fin_currencies_rates_armador_payment')->insertGetId(['ref_armador' => $this->carrier, 'ref_currency' => self::USD, 'type' => 'i']);
        $this->carrierQuote($carrierRate, '2026-11-18', 6);
        $this->defaultRate = DB::table('fin_currencies_rates')->insertGetId(['name' => 'USD DMF', 'ref_currency' => self::USD]);
        DB::table('fin_default_rates')->insert(['ref_currency_rate' => $this->defaultRate, 'default_tax' => 10]);
    }

    public function test_sums_every_equipment_and_shows_what_the_lower_client_rate_costs(): void
    {
        $this->clientQuote($this->defaultRate, '2026-11-18', 5);
        $dry = DB::table('tipo_container')->insertGetId(['nome' => "20' DRY", 'tipo_embarque' => 'm']);
        $this->container($dry, 1);
        $this->item($this->equipment, 1000, 1200);
        $this->item($dry, 700, 900);
        $this->item($this->equipment, 50, 80, $this->expense('THC'));

        [$row] = $this->spread();

        // Armador 6 × 1,035 = 6,21; cliente (5 + 10%) × 1,035 = 5,6925; custo 2 × 1000 + 700.
        $this->assertSame('Dólar (USD)', $row['currency']);
        $this->assertEqualsWithDelta(
            [2700, 6.21, 3300, 5.6925, -0.5175, -1397.25],
            [$row['cost'], $row['carrier_rate'], $row['sale'], $row['client_rate'], $row['difference'], $row['difference_brl']],
            0.0001,
        );
    }

    public function test_uses_the_company_rate_and_spread_before_the_default_one(): void
    {
        $this->clientQuote($this->defaultRate, '2026-11-18', 5);
        $special = DB::table('fin_currencies_rates')->insertGetId(['name' => 'USD Especial', 'ref_currency' => self::USD]);
        DB::table('fin_companies_rates')->insert(['ref_pessoa' => $this->client, 'ref_currency_rate' => $special, 'tax' => 0]);
        $this->clientQuote($special, '2026-11-18', 7);
        $this->item($this->equipment, 1000, 1200);

        $this->assertSame([], $this->spread());
    }

    public function test_says_nothing_without_the_client_quote_of_the_carrier_quote_date(): void
    {
        $this->clientQuote($this->defaultRate, '2026-11-17', 1);
        $this->item($this->equipment, 1000, 1200);

        $this->assertSame([], $this->spread());
    }

    public function test_ignores_carrier_quotes_older_than_the_window(): void
    {
        DB::table('fin_currencies_rates_armador_payment_values')->update(['rate_date' => '2026-10-01']);
        $this->clientQuote($this->defaultRate, '2026-10-01', 1);
        $this->item($this->equipment, 1000, 1200);

        $this->assertSame([], $this->spread());
    }

    public function test_charges_the_weight_or_measure_sale_by_the_factor_respecting_the_minimum(): void
    {
        $this->clientQuote($this->defaultRate, '2026-11-18', 5);
        DB::table('fin_expenses')->where('id', $this->freight)->update(['ref_unity' => 3]);
        DB::table('cotacao_impo')->update(['peso' => 2, 'volume' => 3]);
        DB::table('cotacao_impo_container')->update(['quantidade' => 1]);
        $this->item($this->equipment, 40, 50, minimum: 100);
        $this->item($this->equipment, 10, 20, minimum: 100);

        [$row] = $this->spread();

        $this->assertEqualsWithDelta([50, 250], [$row['cost'], $row['sale']], 0.0001);
    }

    /** @return list<array<string, mixed>> */
    private function spread(): array
    {
        return app(FreightSpread::class)($this->record->fresh());
    }

    private function container(int $equipment, int $quantity): void
    {
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $this->record->getKey(), 'tipo_container_id' => $equipment, 'quantidade' => $quantity]);
    }

    private function item(int $equipment, float $cost, float $sale, ?int $expense = null, ?float $minimum = null): void
    {
        DB::table('cotacao_impo_item')->insert([
            'cotacao_impo_id' => $this->record->getKey(), 'despesa_id' => $expense ?? $this->freight, 'moeda_compra_id' => self::USD,
            'moeda_venda_id' => self::USD, 'valor_compra' => $cost, 'valor_venda' => $sale, 'venda_minimo' => $minimum,
            'tipo_container_id' => $equipment, 'tipo_cobranca' => 'c',
        ]);
    }

    private function carrierQuote(int $rate, string $date, float $value): void
    {
        DB::table('fin_currencies_rates_armador_payment_values')->insert(['ref_currency_rate_armador' => $rate, 'rate' => $value, 'rate_date' => $date, 'created_at' => $date]);
    }

    private function clientQuote(int $rate, string $date, float $value): void
    {
        DB::table('fin_currencies_rates_values')->insert(['ref_currency_rate' => $rate, 'rate' => $value, 'rate_date' => $date, 'created_by' => 1]);
    }
}
