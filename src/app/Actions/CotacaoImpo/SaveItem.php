<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Booking\SaveExpense;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpo/saveItem (legado): cadastra ou altera uma despesa da cotação. Com profit maior que zero, a venda é o custo mais o
 * profit, na moeda do custo. As validações são as do navegador (despesasSuccess.php), que no legado eram a única barreira.
 */
class SaveItem
{
    private const BRL = 1;

    private const BRAZIL = 3;

    private const WEIGHT_MEASURE_UNIT = 3;

    private const REQUIRED = [
        'despesa_id' => 'Informe a Despesa!',
        'moeda_compra_id' => 'Informe a Moeda de Compra!',
        'tipo_cobranca' => 'Informe o Tipo de Cobrança!',
    ];

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_impo_item, menos a cotação, e `profit`
     *
     * @throws DomainException
     */
    public function __invoke(CotacaoImpo $quotation, array $data, ?CotacaoImpoItem $item = null): CotacaoImpoItem
    {
        throw_if($item && (int) $item->cotacao_impo_id !== (int) $quotation->getKey(), DomainException::class, 'A despesa é de outra cotação!');

        $this->validate($quotation, $data);

        $purchase = (float) ($data['valor_compra'] ?? 0);
        $profit = (float) ($data['profit'] ?? 0);
        [$sale, $saleCurrency] = $profit > 0
            ? [$purchase + $profit, $data['moeda_compra_id']]
            : [
                filled($data['valor_venda'] ?? null) ? (float) $data['valor_venda'] : null,
                ($data['moeda_venda_id'] ?? null) ?: null,
            ];

        $item ??= new CotacaoImpoItem(['cotacao_impo_id' => $quotation->getKey()]);

        // Sem equipamento no formulário, o legado mantém o que a despesa já tinha.
        if (filled($data['tipo_container_id'] ?? null)) {
            $item->tipo_container_id = $data['tipo_container_id'];
        }

        $item->forceFill([
            'despesa_id' => $data['despesa_id'],
            'tipo_cobranca' => $data['tipo_cobranca'],
            'moeda_compra_id' => $data['moeda_compra_id'],
            'valor_compra' => $purchase,
            'compra_minimo' => (float) ($data['compra_minimo'] ?? 0) ?: null,
            'moeda_venda_id' => $saleCurrency,
            'valor_venda' => $sale,
            'venda_minimo' => (float) ($data['venda_minimo'] ?? 0) ?: null,
            'all_in' => (bool) ($data['all_in'] ?? false),
            'oculta' => (bool) ($data['oculta'] ?? false),
            'origem' => (bool) ($data['origem'] ?? false),
            'iof' => (bool) ($data['iof'] ?? false),
            'observacao' => (string) ($data['observacao'] ?? ''),
        ])->save();

        return $item;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DomainException
     */
    private function validate(CotacaoImpo $quotation, array $data): void
    {
        foreach (self::REQUIRED as $field => $message) {
            throw_if(blank($data[$field] ?? null), DomainException::class, $message);
        }

        $expense = (int) $data['despesa_id'];
        // As moedas como foram escolhidas no formulário, antes do profit, como no legado.
        $currencies = [(int) $data['moeda_compra_id'], (int) ($data['moeda_venda_id'] ?? 0)];

        throw_if(
            in_array($expense, SaveExpense::OCEAN_FREIGHT, true) && in_array(self::BRL, $currencies, true),
            DomainException::class,
            'O Frete Internacional não pode ser lançado em R$!',
        );

        // Destino fora do Brasil é embarque triangular, e a taxa de origem é cobrada lá fora.
        throw_if(
            in_array($expense, SaveExpense::FEES_IN_REAIS, true)
                && $currencies !== [self::BRL, self::BRL]
                && empty($data['origem'])
                && (int) DB::table('porto')->where('porto_id', $quotation->porto_destino_id)->value('ref_pais') === self::BRAZIL,
            DomainException::class,
            'Essa taxa deve ser lançada com a moeda de Compra e Venda em R$! (o país de destino é o Brasil)',
        );

        if ((int) DB::table('fin_expenses')->where('id', $expense)->value('ref_unity') === self::WEIGHT_MEASURE_UNIT) {
            throw_if((float) ($data['compra_minimo'] ?? 0) === 0.0, DomainException::class, 'Para despesas do tipo W/M é preciso informar o Custo Mínimo!');
            throw_if((float) ($data['venda_minimo'] ?? 0) === 0.0, DomainException::class, 'Para despesas do tipo W/M é preciso informar a Venda Mínima!');
        }
    }
}
