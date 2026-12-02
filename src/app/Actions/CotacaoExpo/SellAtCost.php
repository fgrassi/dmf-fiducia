<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpoItem;

/** cotacaoExpo/custo (legado): "Vender Custo" iguala a venda, o mínimo de venda e a moeda de venda aos de compra. */
class SellAtCost
{
    public function __invoke(CotacaoExpoItem $item): void
    {
        $item->forceFill([
            'valor_venda' => $item->valor_compra,
            'venda_minimo' => $item->compra_minimo,
            'moeda_venda_id' => $item->moeda_compra_id,
        ])->save();
    }
}
