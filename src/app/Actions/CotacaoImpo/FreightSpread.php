<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Atenção: Diferença de Spread (Frete)" de cotacaoImpo/loadDespesas (legado). O aviso aparece quando, em alguma moeda estrangeira
 * das despesas, a taxa do cliente é menor que a taxa de pagamento ao armador (as duas com IOF), e mostra por moeda o custo e a venda
 * do Ocean Freight de todos os equipamentos e o que a diferença das taxas dá em reais.
 *
 * Diferenças do legado, por correção:
 * - os equipamentos são somados; o legado guardava só o último de cada moeda, e o total saía menor;
 * - na cotação fracionada, os custos de mais de um frete W/M são somados (o legado ficava com o último);
 * - sem uma das duas taxas a moeda não é comparada nem aparece; o legado calculava com zero e podia avisar por engano.
 */
class FreightSpread
{
    private const BRL = 1;

    private const IOF = 1.035;

    private const OCEAN_FREIGHT_RULE = 'Ocean Freight';

    private const WEIGHT_MEASURE_UNIT = 3;

    /**
     * Uma linha por moeda; vazio quando não há o que avisar.
     *
     * @return list<array{currency: string, cost: float, carrier_rate: float, sale: float, client_rate: float, difference: float, difference_brl: float}>
     */
    public function __invoke(CotacaoImpo $quotation): array
    {
        $currencies = $quotation->items()->where('moeda_compra_id', '>', self::BRL)->distinct()->pluck('moeda_compra_id');
        $rates = $currencies
            ->mapWithKeys(fn ($currency) => [(int) $currency => $this->rates($quotation, (int) $currency)])
            ->filter();

        if (! $rates->contains(fn (array $rate) => $rate['client'] < $rate['carrier'])) {
            return [];
        }

        [$costs, $sales] = $this->totals($quotation);
        $names = DB::table('cmn_currencies')->whereIn('id', $rates->keys())->get()->keyBy('id');

        return $costs
            ->filter(fn (float $cost, int $currency) => $rates->has($currency))
            ->map(function (float $cost, int $currency) use ($rates, $sales, $names) {
                ['carrier' => $carrier, 'client' => $client] = $rates[$currency];

                return [
                    'currency' => "{$names->get($currency)?->name} ({$names->get($currency)?->symbol})",
                    'cost' => $cost,
                    'carrier_rate' => $carrier,
                    'sale' => $sales->get($currency, 0.0),
                    'client_rate' => $client,
                    'difference' => $client - $carrier,
                    'difference_brl' => ($client - $carrier) * $cost,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * A taxa de pagamento ao armador mais recente das últimas semanas e, na mesma data, a do cliente (a da empresa, senão a padrão),
     * com o spread dela.
     *
     * @return ?array{carrier: float, client: float}
     */
    private function rates(CotacaoImpo $quotation, int $currency): ?array
    {
        $since = today()->setISODate(today()->isoWeekYear(), today()->isoWeek() - 2, 0);

        $carrier = DB::table('fin_currencies_rates_armador_payment_values as v')
            ->join('fin_currencies_rates_armador_payment as r', 'r.id', '=', 'v.ref_currency_rate_armador')
            ->where('r.ref_armador', $quotation->armador_id)
            ->where('r.ref_currency', $currency)
            ->where('r.type', 'i')
            ->where('v.rate_date', '>', $since->toDateString())
            ->orderByDesc('v.rate_date')
            ->orderByDesc('v.id')
            ->first(['v.rate', 'v.rate_date']);

        if (! $carrier) {
            return null;
        }

        $company = DB::table('fin_companies_rates as c')
            ->join('fin_currencies_rates as r', 'r.id', '=', 'c.ref_currency_rate')
            ->where('c.ref_pessoa', $quotation->pessoa_id)
            ->where('r.ref_currency', $currency)
            ->orderBy('c.id')
            ->first(['c.ref_currency_rate', 'c.tax as spread']);

        $client = $company ?? DB::table('fin_default_rates as d')
            ->join('fin_currencies_rates as r', 'r.id', '=', 'd.ref_currency_rate')
            ->where('r.ref_currency', $currency)
            ->orderBy('d.id')
            ->first(['d.ref_currency_rate', 'd.default_tax as spread']);

        $quote = $client ? DB::table('fin_currencies_rates_values')
            ->where('rate_date', $carrier->rate_date)
            ->where('ref_currency_rate', $client->ref_currency_rate)
            ->orderBy('id')
            ->value('rate') : null;

        return $quote === null ? null : [
            'carrier' => $carrier->rate * self::IOF,
            'client' => ($quote + $quote * $client->spread / 100) * self::IOF,
        ];
    }

    /**
     * getAllIn: o Ocean Freight com venda de cada equipamento, vezes a quantidade. O custo entra pela moeda de custo e a venda pela
     * de venda, as do primeiro frete do equipamento.
     *
     * @return array{Collection<int, float>, Collection<int, float>} custos e vendas por moeda
     */
    private function totals(CotacaoImpo $quotation): array
    {
        $freights = $quotation->items()
            ->with('expense')
            ->whereNotNull('moeda_venda_id')
            ->whereIn('despesa_id', DB::table('regra_despesa_cobranca_item as i')
                ->join('regra_despesa_cobranca as r', 'r.regra_despesa_cobranca_id', '=', 'i.regra_despesa_cobranca_id')
                ->where('r.nome', self::OCEAN_FREIGHT_RULE)
                ->select('i.despesa_id'))
            ->orderBy('cotacao_impo_item_id')
            ->get()
            ->groupBy('tipo_container_id');

        // getFatorLcl: na cotação fracionada vale o maior entre peso e volume.
        $factor = max((float) $quotation->peso, (float) $quotation->volume);
        $costs = collect();
        $sales = collect();

        foreach ($quotation->equipamentos() as $equipment) {
            $ofEquipment = $freights->get($equipment->tipo_container_id);

            if (! $ofEquipment) {
                continue;
            }

            $quantity = (int) $equipment->quantidade;
            $first = $ofEquipment->first();
            $cost = $ofEquipment->sum(fn (CotacaoImpoItem $item) => (float) $item->valor_compra);
            $sale = $ofEquipment->sum(fn (CotacaoImpoItem $item) => $factor > 0 && (int) $item->expense?->ref_unity === self::WEIGHT_MEASURE_UNIT
                ? max((float) $item->valor_venda * $factor, (float) $item->venda_minimo)
                : (float) $item->valor_venda);

            $costs[(int) $first->moeda_compra_id] = $costs->get((int) $first->moeda_compra_id, 0.0) + $cost * $quantity;
            $sales[(int) $first->moeda_venda_id] = $sales->get((int) $first->moeda_venda_id, 0.0) + $sale * $quantity;
        }

        return [$costs, $sales];
    }
}
