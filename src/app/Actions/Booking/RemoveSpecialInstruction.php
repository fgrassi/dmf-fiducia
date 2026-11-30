<?php

namespace App\Actions\Booking;

use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * booking/removerInstrucaoEspecial (legado): apaga a instrução especial que a reserva mostra (a primeira lançada), com a
 * justificativa no rastreamento. Incluir e alterar ficam na edição da reserva. Diferença do legado: o texto vai escapado.
 */
class RemoveSpecialInstruction
{
    public function __construct(private BookingLog $log) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return $booking->specialInstruction() !== null
            && (! $user->onlyOperation() || $user->onlyOperation() === $booking->impor_expor);
    }

    /** @throws DomainException */
    public function __invoke(Embarque $booking, string $justification, User $user): void
    {
        throw_unless(self::allows($booking, $user), DomainException::class, 'Não há instrução especial que você possa remover.');
        throw_if(blank(trim($justification)), DomainException::class, 'É necessário informar a justificativa.');

        DB::transaction(function () use ($booking, $justification, $user) {
            $instruction = $booking->specialInstruction();

            $this->log->track(
                $booking->getKey(),
                'Instrução Especial removida',
                'A Instrução Especial "'.e($instruction->instrucao).'" foi removida.',
                $user->getKey(),
                'd',
                $justification,
            );

            DB::table('instrucao_especial_embarque')->where('instrucao_especial_embarque_id', $instruction->instrucao_especial_embarque_id)->delete();
        });
    }
}
