<?php

namespace App\Actions\Correio;

use App\Models\ControleCorreio;
use App\Models\CtrCorreioEmbarque;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * incluirEmbarque (legado): liga mais uma reserva ao envio, refaz o rateio nas reservas que já tinham e lança a despesa CORREIO
 * na nova. Recusa se uma das reservas atuais já estiver numa capa.
 *
 * Diferença do legado: a reserva que já está no envio recusa (ele criava um segundo vínculo e uma segunda despesa).
 *
 * @throws DomainException
 */
class AddMailingBooking
{
    public function __construct(private MailingExpense $expense) {}

    public function __invoke(ControleCorreio $mailing, int $bookingId): CtrCorreioEmbarque
    {
        throw_if($this->expense->isInCover($mailing), DomainException::class, 'Embarque NÃO pode ser Incluído: a despesa já está numa capa de contabilidade.');
        throw_if($mailing->bookings()->where('embarque_id', $bookingId)->exists(), DomainException::class, 'Este embarque já está no envio.');

        return DB::transaction(function () use ($mailing, $bookingId) {
            $link = $mailing->bookings()->create(['embarque_id' => $bookingId]);
            $this->expense->share($mailing);
            $this->expense->create($bookingId, (float) $mailing->valor / $mailing->bookings()->count());

            return $link;
        });
    }
}
