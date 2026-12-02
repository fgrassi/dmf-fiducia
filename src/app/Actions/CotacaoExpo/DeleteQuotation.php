<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/delete (legado): apaga as despesas, os equipamentos e a cotação.
 *
 * Diferença do legado, por correção: uma cotação com reserva ligada não é apagada. O legado a apagava e deixava a reserva
 * apontando para uma cotação que não existe mais.
 */
class DeleteQuotation
{
    /** @throws DomainException */
    public function __invoke(CotacaoExpo $quotation): void
    {
        throw_if(
            $quotation->embarques()->exists(),
            DomainException::class,
            'A cotação está ligada a uma reserva e não pode ser excluída!',
        );

        DB::transaction(function () use ($quotation) {
            $quotation->items()->delete();
            $quotation->containers()->delete();
            $quotation->delete();
        });
    }
}
