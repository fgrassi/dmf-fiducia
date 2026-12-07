<?php

namespace App\Actions\ClientBoletos;

use App\Enums\Alert;
use App\Models\FinClientsBoleto;
use App\Models\User;

/** clientBoleto/removeCliente (legado): remove o prazo negociado e avisa o financeiro com a justificativa. */
class DeleteClientBoleto
{
    public function __invoke(FinClientsBoleto $row, string $justification, User $user): void
    {
        $client = $row->client;

        Alert::ClientBoletoRemoved->sendTemplate([
            'cliente' => $client?->nome,
            'cnpj' => $client?->cnpj,
            'justificativa' => $justification,
            'usuario' => $user->getFilamentName(),
        ]);

        $row->delete();
    }
}
