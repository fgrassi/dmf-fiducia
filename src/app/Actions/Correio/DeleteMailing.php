<?php

namespace App\Actions\Correio;

use App\Models\ControleCorreio;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * remove (legado): apaga o envio, as ligações e a despesa CORREIO de cada reserva, salvo se uma delas já estiver numa capa.
 *
 * Diferença do legado: ele apagava todas as despesas CORREIO da reserva, inclusive as de outros envios dela; aqui só a primeira,
 * a que o rateio usa.
 *
 * @throws DomainException
 */
class DeleteMailing
{
    public function __construct(private MailingExpense $expense) {}

    public function __invoke(ControleCorreio $mailing): void
    {
        throw_if($this->expense->isInCover($mailing), DomainException::class, 'Registro NÃO pode ser removido: a despesa já está numa capa de contabilidade.');

        DB::transaction(function () use ($mailing) {
            foreach ($mailing->bookings as $link) {
                $this->expense->delete($link->embarque_id);
                $link->delete();
            }

            $mailing->delete();
        });
    }
}
