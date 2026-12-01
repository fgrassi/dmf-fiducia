<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpoItem;

/** cotacaoImpo/custo (legado): "Vender Custo" iguala a venda ao custo, na mesma moeda. */
class SellAtCost
{
    public function __invoke(CotacaoImpoItem $item): void
    {
        $item->forceFill(['valor_venda' => $item->valor_compra, 'moeda_venda_id' => $item->moeda_compra_id])->save();
    }
}
