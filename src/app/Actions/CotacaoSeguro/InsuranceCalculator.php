<?php

namespace App\Actions\CotacaoSeguro;

/**
 * A calculadora de seguro da tela (calcularCusto10 do legado): as despesas são 10% de FOB + frete (ou zero, sem incluí-las),
 * o custo e a venda são os percentuais sobre FOB + frete + despesas, e a venda sobe até dar o profit mínimo.
 */
class InsuranceCalculator
{
    public const COST_RATE = 0.09;

    public const SALE_RATE = 0.15;

    public const MIN_PROFIT = 30.0;

    /** @return array{despesas: float, custo: float, venda: float, profit: float} */
    public function __invoke(float $fob, float $freight, bool $withExpenses = true, float $costRate = self::COST_RATE, float $saleRate = self::SALE_RATE, float $minProfit = self::MIN_PROFIT): array
    {
        $expenses = $withExpenses ? ($fob + $freight) * 0.10 : 0.0;
        $base = $fob + $freight + $expenses;
        $cost = $base * $costRate / 100;
        $sale = max($base * $saleRate / 100, $cost + $minProfit);

        return ['despesas' => round($expenses, 2), 'custo' => round($cost, 2), 'venda' => round($sale, 2), 'profit' => round($sale - $cost, 2)];
    }
}
