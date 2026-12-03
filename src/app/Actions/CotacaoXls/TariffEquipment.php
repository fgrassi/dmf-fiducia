<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXls;
use App\Models\CotacaoXlsItem;
use App\Models\CotacaoXlsItemValor;
use Illuminate\Support\Facades\DB;

/** cotacaoXls/addCtn e removeTipo (legado): os equipamentos do tarifário são os fretes das rotas. */
class TariffEquipment
{
    public function __construct(private ImportMatrices $import) {}

    /** Frete zerado, em dólar, em cada rota e as matrizes desse equipamento. Uma rota que já tem o equipamento não o repete. */
    public function add(CotacaoXls $quotation, int $equipmentId): void
    {
        DB::transaction(function () use ($quotation, $equipmentId) {
            $quotation->items()->get()->each(function (CotacaoXlsItem $route) use ($equipmentId) {
                if (! $route->valores()->where('tipo_container_id', $equipmentId)->exists()) {
                    $route->valores()->create(['tipo_container_id' => $equipmentId, 'moeda_id' => ImportMatrices::USD, 'valor' => 0]);
                }

                ($this->import)($route, onlyEquipment: $equipmentId);
            });
        });
    }

    /** Sai o frete do equipamento em todas as rotas; as taxas de destino dele ficam gravadas, mas fora da tela e do Excel. */
    public function remove(CotacaoXls $quotation, int $equipmentId): void
    {
        CotacaoXlsItemValor::query()
            ->whereIn('cotacao_xls_item_id', $quotation->items()->select('cotacao_xls_item'))
            ->where('tipo_container_id', $equipmentId)
            ->delete();
    }
}
