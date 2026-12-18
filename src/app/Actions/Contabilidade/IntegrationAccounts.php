<?php

namespace App\Actions\Contabilidade;

use Illuminate\Support\Str;

/**
 * Plano de contas da Propar para o arquivo de lançamentos (6000/6100), IntegracaoContabilContas do legado.
 * A variação cambial (ativa 438, passiva 437) só entra no arquivo enquanto os dois códigos estiverem informados.
 */
class IntegrationAccounts
{
    /** Registro |0000| no início de todo arquivo: CNPJ da DMF, sem máscara. */
    public const COMPANY_CNPJ = '07052088000134';

    public const CLIENTS = '2018';

    private const REVENUE = ['i' => '2226', 'e' => '2227'];

    private const COST = ['i' => '2228', 'e' => '2229'];

    private const BANK_BY_NUMBER = ['1' => '1100', '748' => '1102', '341' => '1104', '33' => '1107', '237' => '2087'];

    private const BANK_BY_NAME = ['SICREDI' => '1102', 'ITAU' => '1104', 'BRADESCO' => '2087', 'SANTANDER' => '1107', 'BRASIL' => '1100'];

    /** Variação cambial informada pela Propar: ativa (ganho, pago abaixo do principal) e passiva (perda, pago acima). */
    private const EXCHANGE_GAIN = '438';

    private const EXCHANGE_LOSS = '437';

    /** Conta de receita da operação (i|e); vazia sem importação ou exportação. */
    public static function revenue(string $operation): string
    {
        return self::REVENUE[$operation] ?? '';
    }

    /** Conta de custo da operação (i|e); vazia sem importação ou exportação. */
    public static function cost(string $operation): string
    {
        return self::COST[$operation] ?? '';
    }

    public static function exchangeGain(): string
    {
        return self::EXCHANGE_GAIN;
    }

    public static function exchangeLoss(): string
    {
        return self::EXCHANGE_LOSS;
    }

    public static function exchangeVariationConfigured(): bool
    {
        return self::EXCHANGE_GAIN !== '' && self::EXCHANGE_LOSS !== '';
    }

    /** Código contábil do banco da DMF (cmn_banks): pelo número, senão pelo nome. */
    public static function bank(?string $name, ?string $number): string
    {
        $digits = ltrim(preg_replace('/\D/', '', (string) $number), '0');

        if (isset(self::BANK_BY_NUMBER[$digits])) {
            return self::BANK_BY_NUMBER[$digits];
        }

        $text = self::withoutAccents((string) $name);

        foreach (self::BANK_BY_NAME as $word => $code) {
            if (str_contains($text, $word)) {
                return $code;
            }
        }

        return '';
    }

    public static function withoutAccents(string $text): string
    {
        return Str::upper(Str::ascii(trim($text)));
    }
}
