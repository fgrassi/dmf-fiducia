<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXls;
use App\Models\CotacaoXlsItem;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoXls/incluiItem (legado): uma rota nova para o armador, com a observação do armador (uma por tarifário) e o frete zerado,
 * em dólar, de cada equipamento do tarifário (ou do 20' STD, num tarifário sem equipamento).
 */
class AddCarrier
{
    /** tipo_container 20' STD. */
    public const DEFAULT_EQUIPMENT = 6;

    public function __construct(private CarrierNotes $notes) {}

    public function __invoke(CotacaoXls $quotation, int $carrierId): CotacaoXlsItem
    {
        $equipments = $quotation->equipmentIds();

        return $this->route($quotation, $carrierId, $equipments->isEmpty() ? [self::DEFAULT_EQUIPMENT] : $equipments->all());
    }

    /** @param  list<int>  $equipmentIds */
    public function route(CotacaoXls $quotation, int $carrierId, array $equipmentIds): CotacaoXlsItem
    {
        return DB::transaction(function () use ($quotation, $carrierId, $equipmentIds) {
            $route = $quotation->items()->create(['armador_id' => $carrierId]);
            $this->notes->ensure((int) $quotation->getKey(), $carrierId);

            foreach ($equipmentIds as $equipment) {
                $route->valores()->create(['tipo_container_id' => $equipment, 'moeda_id' => ImportMatrices::USD, 'valor' => 0]);
            }

            return $route;
        });
    }
}
