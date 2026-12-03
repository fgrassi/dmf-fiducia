<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXls;
use App\Models\CotacaoXlsArmadorDespesa;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoXls/incluiDespesa, removeLinhaDespesa e as edições das células vazias (legado): as taxas de destino de um armador, uma por
 * despesa, destino e equipamento do tarifário.
 *
 * Diferenças do legado, por correção: a despesa incluída abre as células de todos os equipamentos do tarifário (o legado usava só
 * os equipamentos que o armador já tinha em alguma taxa, e num armador sem taxa a despesa não aparecia) e incluir de novo só
 * completa as células que faltam, sem repetir.
 */
class TariffFees
{
    public function add(CotacaoXls $quotation, int $carrierId, int $expenseId): void
    {
        DB::transaction(function () use ($quotation, $carrierId, $expenseId) {
            foreach ($quotation->destinationIds() as $port) {
                foreach ($quotation->equipmentIds() as $equipment) {
                    $this->cell($quotation, $carrierId, $expenseId, $port, $equipment)->save();
                }
            }
        });
    }

    public function remove(CotacaoXls $quotation, int $carrierId, int $expenseId): void
    {
        $quotation->despesas()->where('armador_id', $carrierId)->where('despesa_id', $expenseId)->delete();
    }

    /** A taxa da célula, nova (sem gravar) quando ainda não existe. */
    public function cell(CotacaoXls $quotation, int $carrierId, int $expenseId, int $portId, int $equipmentId): CotacaoXlsArmadorDespesa
    {
        $key = [
            'cotacao_xls_id' => $quotation->getKey(),
            'armador_id' => $carrierId,
            'despesa_id' => $expenseId,
            'porto_id' => $portId,
            'tipo_container_id' => $equipmentId,
        ];

        return CotacaoXlsArmadorDespesa::query()->where($key)->orderBy('cotacao_xls_armador_despesa_id')->first() ?? new CotacaoXlsArmadorDespesa($key);
    }
}
