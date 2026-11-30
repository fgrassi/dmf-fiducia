<?php

namespace App\Actions\Booking\ShipmentDocuments;

use App\Actions\Booking\ShippingInstruction\AddInstructionFile;
use App\Enums\Alert;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/** booking/saveDocs (legado): guarda o documento; MBL de importação pede a aprovação por e-mail. */
class AddShipmentDocument
{
    public function __construct(private AddInstructionFile $store) {}

    public function __invoke(Embarque $booking, int $typeId, UploadedFile $file, User $user): EmbEmbarqueFile
    {
        ShipmentDocuments::authorize($booking, $user);

        $document = ($this->store)($booking, $typeId, $file, $user->getKey(), instruction: false);

        if ($typeId === ShipmentDocuments::MASTER_BL && $booking->impor_expor === 'i') {
            Alert::MblAwaitingApproval->send(
                "[AVISO] MBL disponível para aprovação - {$booking->booking} - {$booking->cliente?->nome}",
                MblNotice::html('Segue abaixo informações do MBL que está disponível para aprovação.', [
                    'Reserva' => $booking->booking,
                    'Arquivo' => $document->file->name,
                    'Incluído por' => $user->nome,
                    'Incluído em' => now()->format('d-m-Y H:i:s'),
                ]),
            );
        }

        return $document;
    }
}
