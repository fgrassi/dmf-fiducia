<?php

namespace App\Actions\Contabilidade;

use Illuminate\Support\Str;

/**
 * Arquivo de lançamentos da Propar (IntegracaoContabilEscritor do legado): cada lote começa com o pai |6000|V|||| e segue com dois
 * ou mais filhos |6100|dd/mm/aaaa|débito|crédito|valor||histórico|||.
 *
 * @phpstan-type Leg array{data:string, debito:string, credito:string, valor:float, historico:string}
 */
class IntegrationFileWriter
{
    /**
     * @param  list<list<Leg>>  $batches
     */
    public function render(array $batches): string
    {
        $lines = [];

        foreach ($batches as $legs) {
            $children = array_values(array_filter(array_map($this->line(...), $legs)));

            if (count($children) >= 2) {
                $lines = [...$lines, '|6000|V||||', ...$children];
            }
        }

        return $lines === [] ? '' : implode("\r\n", ['|0000|'.IntegrationAccounts::COMPANY_CNPJ.'|', ...$lines])."\r\n";
    }

    /**
     * @param  Leg  $leg
     */
    public function line(array $leg): string
    {
        $date = $this->brazilianDate($leg['data']);

        if ($date === '' || $leg['valor'] <= 0.009 || ($leg['debito'] === '' && $leg['credito'] === '')) {
            return '';
        }

        return '|6100|'.$date.'|'.$leg['debito'].'|'.$leg['credito'].'|'.number_format(round($leg['valor'], 2), 2, ',', '').'||'.$this->history($leg['historico']).'|||';
    }

    /**
     * @param  list<Leg>  $legs
     */
    public function balanced(array $legs): bool
    {
        $debit = $credit = 0.0;

        foreach ($legs as $leg) {
            $value = round($leg['valor'], 2);

            if ($value <= 0.009) {
                continue;
            }

            $debit += $leg['debito'] !== '' ? $value : 0;
            $credit += $leg['credito'] !== '' ? $value : 0;
        }

        return abs(round($debit, 2) - round($credit, 2)) <= 0.01;
    }

    public function brazilianDate(string $ymd): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '';
    }

    /** A Propar não importa acento nem caractere especial: só letras, números, espaço, ponto, barra e hífen, até 500 caracteres. */
    public function history(string $text): string
    {
        $text = str_replace(['Nº', 'N°', 'nº', 'n°'], 'N.', $text);
        $text = Str::ascii(str_replace(['&', 'º', 'ª', '°'], [' E ', '', '', ''], $text));

        return substr(trim(preg_replace(['/[^A-Za-z0-9 .\/-]/', '/\s+/'], ' ', $text)), 0, 500);
    }
}
