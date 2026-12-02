<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CmnClientFup;
use App\Models\CotacaoExpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/finalizar (legado): só a cotação Criada se finaliza, com uma justificativa que vira um follow up do cliente.
 */
class FinishQuotation
{
    /** @throws DomainException */
    public function __invoke(CotacaoExpo $quotation, string $justification, User $user): void
    {
        throw_if((int) $quotation->status !== CotacaoExpo::CREATED, DomainException::class, 'Esta cotação não pode ser finalizada.');

        $justification = trim($justification);
        throw_if($justification === '', DomainException::class, 'A justificativa é obrigatória.');

        DB::transaction(function () use ($quotation, $justification, $user) {
            $quotation->forceFill(['status' => CotacaoExpo::FINISHED])->save();

            CmnClientFup::forExportQuotation($quotation, "Cotação {$quotation->referencia} finalizada: {$justification}", $user);
        });
    }
}
