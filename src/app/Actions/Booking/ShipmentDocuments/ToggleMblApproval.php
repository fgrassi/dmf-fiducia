<?php

namespace App\Actions\Booking\ShipmentDocuments;

use App\Enums\Alert;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\User;
use DomainException;

/** booking/mudaStatus (legado): aprova ou desaprova o MBL de importação; a aprovação avisa a documentação. */
class ToggleMblApproval
{
    /** No legado, o botão só aparece para quem tem a credencial da importação. */
    public static function allows(Embarque $booking, EmbEmbarqueFile $document, User $user): bool
    {
        return $booking->impor_expor === 'i'
            && ShipmentDocuments::allowsChanges($booking, $user)
            && (int) $document->ref_file_type === ShipmentDocuments::MASTER_BL
            && $user->hasLegacyCredential('import');
    }

    /** @throws DomainException */
    public function __invoke(Embarque $booking, EmbEmbarqueFile $document, User $user): bool
    {
        throw_unless(
            (int) $document->ref_embarque === $booking->getKey() && self::allows($booking, $document, $user),
            DomainException::class,
            'Você não pode aprovar este documento.',
        );

        $file = $document->file;
        $approve = $file->status !== ShipmentDocuments::APPROVED;

        $file->forceFill($approve
            ? ['status' => ShipmentDocuments::APPROVED, 'approved_at' => today()->toDateString(), 'approved_by' => $user->getKey()]
            : ['status' => 'n', 'updated_at' => today()->toDateString(), 'updated_by' => $user->getKey()])
            ->save();

        if ($approve) {
            Alert::MblApproved->send(
                "[AVISO] MBL Aprovado - {$booking->booking} - {$booking->cliente?->nome}",
                MblNotice::html('Segue abaixo informações do MBL que foi aprovado.', [
                    'Reserva' => $booking->booking,
                    'Arquivo' => $file->name,
                    'Aprovado por' => $user->nome,
                    'Aprovado em' => now()->format('d-m-Y H:i:s'),
                ]),
            );
        }

        return $approve;
    }
}
