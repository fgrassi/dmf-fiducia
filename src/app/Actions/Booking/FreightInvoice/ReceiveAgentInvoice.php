<?php

namespace App\Actions\Booking\FreightInvoice;

use App\Actions\Booking\ShippingInstruction\AddInstructionFile;
use App\Enums\Alert;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

/**
 * confirmacao/home/invoice (legado): guarda nos Documentos de Embarque a freight invoice que o agente de origem enviou pelo link e
 * avisa a importação. A reserva recebe um arquivo só por esta página.
 */
class ReceiveAgentInvoice
{
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];

    public function __construct(private AddInstructionFile $store) {}

    public static function received(Embarque $booking): bool
    {
        return RequestAgentInvoice::hasDocument($booking->getKey(), [EmbEmbarqueFile::DMF_INVOICE]);
    }

    /** @return bool false se a reserva já tinha a invoice */
    public function __invoke(Embarque $booking, UploadedFile $file): bool
    {
        // dois envios do mesmo link ao mesmo tempo não gravam dois arquivos
        $stored = Cache::lock("agent-invoice:{$booking->getKey()}", 60)->block(10, function () use ($booking, $file) {
            if (self::received($booking)) {
                return false;
            }

            ($this->store)($booking, EmbEmbarqueFile::DMF_INVOICE, $file, null, instruction: false, subject: 'Freight Invoice enviada pelo agente de origem');

            return true;
        });

        if ($stored) {
            // o arquivo já está gravado: falha no aviso não pode virar erro para o agente
            rescue(fn () => Alert::AgentInvoiceReceived->send(
                "Freight Invoice recebida do agente | {$booking->booking}",
                '<p>O agente de origem enviou a freight invoice da reserva <strong>'.e($booking->booking).'</strong>.</p>'
                    .'<p>O arquivo está em Documentos de Embarque, tipo FREIGHT INVOICE.</p>'
                    .'<p>House BL: '.e($booking->house_bl).'<br />Master BL: '.e($booking->master_bl).'</p>',
            ));
        }

        return $stored;
    }
}
