<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoItem;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/saveItem (legado): cadastra ou altera uma despesa da cotação. Com profit maior que zero, a venda é o custo mais o
 * profit, na moeda do custo. As validações são as do navegador (despesasSuccess.php), que no legado eram a única barreira.
 *
 * Diferença do legado, por correção: o tipo de cobrança vem do formulário. O legado nunca o enviava e a despesa lançada à mão
 * ficava sem cobrança, o que apagava a coluna do PDF e escondia o aviso de margem.
 */
class SaveItem
{
    private const WEIGHT_MEASURE_UNIT = 3;

    private const REQUIRED = [
        'despesa_id' => 'Informe a Despesa!',
        'moeda_compra_id' => 'Informe a Moeda de Compra!',
    ];

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_expo_item, menos a cotação, e `profit`
     *
     * @throws DomainException
     */
    public function __invoke(CotacaoExpo $quotation, array $data, ?CotacaoExpoItem $item = null): CotacaoExpoItem
    {
        throw_if($item && (int) $item->cotacao_expo_id !== (int) $quotation->getKey(), DomainException::class, 'A despesa é de outra cotação!');

        $this->validate($data);

        $purchase = (float) ($data['valor_compra'] ?? 0);
        $profit = (float) ($data['profit'] ?? 0);
        [$sale, $saleCurrency] = $profit > 0
            ? [$purchase + $profit, $data['moeda_compra_id']]
            : [
                filled($data['valor_venda'] ?? null) ? (float) $data['valor_venda'] : null,
                ($data['moeda_venda_id'] ?? null) ?: null,
            ];

        $item ??= new CotacaoExpoItem(['cotacao_expo_id' => $quotation->getKey()]);

        $item->forceFill([
            'despesa_id' => $data['despesa_id'],
            'tipo_container_id' => ($data['tipo_container_id'] ?? null) ?: null,
            'tipo_cobranca' => ($data['tipo_cobranca'] ?? null) ?: null,
            'local' => ($data['local'] ?? null) ?: null,
            'moeda_compra_id' => $data['moeda_compra_id'],
            'valor_compra' => $purchase,
            'compra_minimo' => (float) ($data['compra_minimo'] ?? 0) ?: null,
            'moeda_venda_id' => $saleCurrency,
            'valor_venda' => $sale,
            'venda_minimo' => (float) ($data['venda_minimo'] ?? 0) ?: null,
            'all_in' => (bool) ($data['all_in'] ?? false),
            'oculta' => (bool) ($data['oculta'] ?? false),
        ])->save();

        return $item;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException
     */
    private function validate(array $data): void
    {
        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        if ((int) DB::table('fin_expenses')->where('id', $data['despesa_id'])->value('ref_unity') === self::WEIGHT_MEASURE_UNIT) {
            throw_if((float) ($data['compra_minimo'] ?? 0) === 0.0, DomainException::class, 'Para despesas do tipo W/M é preciso informar o Custo Mínimo');
            throw_if((float) ($data['venda_minimo'] ?? 0) === 0.0, DomainException::class, 'Para despesas do tipo W/M é preciso informar a Venda Mínima');
        }
    }
}
