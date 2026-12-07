<?php

namespace App\Actions\Correio;

use App\Models\CtrCorreioEmbarque;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * removeEmbarque (legado): desliga a reserva do envio, apaga a despesa CORREIO dela e refaz o rateio nas que ficam. Recusa se uma
 * das reservas do envio já estiver numa capa.
 *
 * @throws DomainException
 */
class RemoveMailingBooking
{
    public function __construct(private MailingExpense $expense) {}

    public function __invoke(CtrCorreioEmbarque $link): void
    {
        $mailing = $link->mailing;

        throw_if($this->expense->isInCover($mailing), DomainException::class, 'Embarque NÃO pode ser removido: a despesa já está numa capa de contabilidade.');

        DB::transaction(function () use ($link, $mailing) {
            $this->expense->delete($link->embarque_id);
            $link->delete();
            $this->expense->share($mailing);
        });
    }
}
