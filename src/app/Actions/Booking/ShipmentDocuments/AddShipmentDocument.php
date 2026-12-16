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

    public function __invoke(Embarque $booking, int $typeId, UploadedFile $file, User $user, ?int $payerBankId = null): EmbEmbarqueFile
    {
        ShipmentDocuments::authorize($booking, $user);

        $document = ($this->store)($booking, $typeId, $file, $user->getKey(), instruction: false, payerBankId: $payerBankId);

        if ($typeId === ShipmentDocuments::MASTER_BL && $booking->impor_expor === 'i') {
            Alert::MblAwaitingApproval->sendTemplate([
                'cliente' => $booking->cliente?->nome,
                'logo' => MblNotice::logo(),
                'arquivo' => $document->file->name,
                'usuario' => $user->nome,
                'data_hora' => now()->format('d-m-Y H:i:s'),
            ], $booking->getKey());
        }

        return $document;
    }
}
