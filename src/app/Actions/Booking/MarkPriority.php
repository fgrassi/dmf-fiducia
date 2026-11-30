<?php

namespace App\Actions\Booking;

use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * common/addPrioritario (legado): marca a importação como prioritária e registra no rastreamento. Como no legado, não há como
 * desmarcar.
 */
class MarkPriority
{
    public function __construct(private BookingLog $log) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return $booking->impor_expor === 'i'
            && (int) $booking->flag_prioritario !== 1
            && $booking->finalizado !== ChangeStatus::CANCELLED
            && (! $user->onlyOperation() || $user->onlyOperation() === 'i');
    }

    /** @throws DomainException */
    public function __invoke(Embarque $booking, User $user): void
    {
        throw_unless(self::allows($booking->fresh(), $user), DomainException::class, 'Esta reserva não pode ser marcada como prioritária.');

        DB::transaction(function () use ($booking, $user) {
            $booking->forceFill(['flag_prioritario' => 1])->save();
            $this->log->track($booking->getKey(), 'Definido como prioritário', 'O Embarque foi definido como prioritário', $user->getKey());
        });
    }
}
