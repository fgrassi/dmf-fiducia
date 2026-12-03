<?php

namespace App\Actions\CotacaoImpoAereo;

use App\Models\CotacaoImpoAereo;
use App\Models\CotacaoImpoAereoItem;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpoAereo/saveItem (legado): cadastra ou altera uma despesa da cotação. Sem venda (ou com venda zero), a venda é o custo
 * mais o profit, na moeda do custo; com venda informada, o profit é ignorado. As validações são as do navegador
 * (despesasSuccess.php), que no legado eram a única barreira.
 */
class SaveItem
{
    private const REQUIRED = [
        'despesa_id' => 'Informe a Despesa!',
        'tipo_container_id' => 'Informe o Equipamento!',
        'moeda_compra_id' => 'Informe a Moeda de Compra!',
        'tipo_cobranca' => 'Informe o Tipo de Cobrança!',
    ];

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_impo_aereo_item, menos a cotação, e `profit`
     *
     * @throws DomainException
     */
    public function __invoke(CotacaoImpoAereo $quotation, array $data, ?CotacaoImpoAereoItem $item = null): CotacaoImpoAereoItem
    {
        throw_if($item && (int) $item->cotacao_impo_aereo_id !== (int) $quotation->getKey(), DomainException::class, 'A despesa é de outra cotação!');

        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        if ((int) DB::table('fin_expenses')->where('id', $data['despesa_id'])->value('ref_unity') === CotacaoImpoAereoItem::WEIGHT_MEASURE_UNIT) {
            throw_if((float) ($data['compra_minimo'] ?? 0) === 0.0, DomainException::class, 'Para despesas do tipo W/M é preciso informar o Custo Mínimo');
            throw_if((float) ($data['venda_minimo'] ?? 0) === 0.0, DomainException::class, 'Para despesas do tipo W/M é preciso informar a Venda Mínima');
        }

        $purchase = (float) ($data['valor_compra'] ?? 0);
        [$sale, $saleCurrency] = (float) ($data['valor_venda'] ?? 0) === 0.0
            ? [$purchase + (float) ($data['profit'] ?? 0), $data['moeda_compra_id']]
            : [(float) $data['valor_venda'], ($data['moeda_venda_id'] ?? null) ?: null];

        $item ??= new CotacaoImpoAereoItem(['cotacao_impo_aereo_id' => $quotation->getKey()]);
        $item->forceFill([
            'despesa_id' => $data['despesa_id'],
            'tipo_container_id' => $data['tipo_container_id'],
            'tipo_cobranca' => $data['tipo_cobranca'],
            'tipo_despesa' => $data['tipo_despesa'] ?? 'f',
            'moeda_compra_id' => $data['moeda_compra_id'],
            'valor_compra' => $purchase,
            'compra_minimo' => (float) ($data['compra_minimo'] ?? 0) ?: null,
            'moeda_venda_id' => $saleCurrency,
            'valor_venda' => $sale,
            'venda_minimo' => (float) ($data['venda_minimo'] ?? 0) ?: null,
            'perc' => (float) ($data['perc'] ?? 0),
            'all_in' => (bool) ($data['all_in'] ?? false),
            'oculta' => (bool) ($data['oculta'] ?? false),
            'iof' => (bool) ($data['iof'] ?? false),
            'observacao' => (string) ($data['observacao'] ?? ''),
        ])->save();

        return $item;
    }
}
