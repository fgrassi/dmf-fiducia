<?php

namespace App\Actions\AgentDirectory;

use App\Models\AgenteContato;

/** agente/removeContact (legado): não exclui o último contato do agente na operação dele (ou o último, se não tem operação). */
class DeleteAgentContact
{
    public function __invoke(AgenteContato $contact): bool
    {
        $contacts = AgenteContato::query()
            ->where('ref_pessoa', $contact->ref_pessoa)
            ->when($contact->operacao, fn ($query, string $operation) => $query->where('operacao', $operation))
            ->count();

        return $contacts > 1 && (bool) $contact->delete();
    }
}
