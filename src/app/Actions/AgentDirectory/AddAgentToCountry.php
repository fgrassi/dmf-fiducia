<?php

namespace App\Actions\AgentDirectory;

use App\Models\AgentePais;
use App\Models\Pessoa;
use Illuminate\Support\Facades\DB;

/**
 * agente/verificaAgente + addAgentePais (legado): inclui o agente no diretório do país (ordem 1) com um contato. Se o
 * agente ainda não tem país no cadastro, passa a ter este. Agente já cadastrado no país: não grava nada.
 */
class AddAgentToCountry
{
    /** @return bool false: o agente já estava no país */
    public function __invoke(int $agentId, int $countryId, string $contactName, string $contactEmail, int $userId): bool
    {
        if (AgentePais::where('agente_id', $agentId)->where('pais_id', $countryId)->exists()) {
            return false;
        }

        DB::transaction(function () use ($agentId, $countryId, $contactName, $contactEmail, $userId) {
            AgentePais::create([
                'agente_id' => $agentId,
                'pais_id' => $countryId,
                'ordem' => 1,
                'created_at' => now(),
                'created_by' => $userId,
            ]);

            Pessoa::whereKey($agentId)
                ->where(fn ($query) => $query->whereNull('paises_id')->orWhere('paises_id', 0))
                ->update(['paises_id' => $countryId]);

            DB::table('agente_contato')->insert([
                'ref_pessoa' => $agentId,
                'name' => $contactName,
                'email' => $contactEmail,
                'created_at' => now(),
                'created_by' => $userId,
            ]);
        });

        return true;
    }
}
