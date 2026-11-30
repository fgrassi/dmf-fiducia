<?php

namespace App\Actions\Booking\Quotation;

use App\Actions\Booking\BookingLog;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** booking/removeCotacaoExpo (legado): tira a cotação da exportação; os dados e as despesas que vieram dela ficam. */
class UnlinkExportQuotation
{
    public function __construct(private LinkQuotation $link, private BookingLog $log, private SyncExportQuotationStatus $syncStatus) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return $booking->impor_expor === 'e' && (bool) $booking->cotacao_expo_id && LinkQuotation::allows($booking, $user);
    }

    /** @throws DomainException */
    public function __invoke(Embarque $booking, User $user): void
    {
        $booking = $booking->fresh();
        throw_unless(self::allows($booking, $user), DomainException::class, 'A cotação desta reserva não pode ser desvinculada.');

        DB::transaction(function () use ($booking, $user) {
            $quotationId = (int) $booking->cotacao_expo_id;
            $reference = $this->link->reference($booking, $quotationId);

            $booking->forceFill(['cotacao_expo_id' => null])->save();
            ($this->syncStatus)($quotationId);

            $this->log->track($booking->getKey(), 'Cotação desvinculada à Reserva', 'A reserva teve a cotação '.e($reference).' desvinculada', $user->getKey(), 'a');
        });
    }
}
