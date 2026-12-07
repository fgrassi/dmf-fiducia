<?php

namespace App\Actions\AgentDirectory;

use App\Models\Pessoa;

/** agente/editCustoDmf, editMoedaCustoDmf, editCustoAgente e editMoedaCustoAgente (legado): o custo do courier e quem o alterou. */
class SaveCourierCost
{
    public const DMF = 'dmf';

    public const AGENT = 'agente';

    /** @param  self::DMF|self::AGENT  $side */
    public function __invoke(Pessoa $agent, string $side, ?int $currencyId, ?float $value, int $userId): void
    {
        $agent->forceFill([
            "moeda_custo_courier_{$side}_id" => $currencyId,
            "custo_courier_{$side}" => $value,
            "updated_by_custo_courier_{$side}" => $userId,
            "updated_at_custo_courier_{$side}" => now(),
        ])->save();
    }
}
