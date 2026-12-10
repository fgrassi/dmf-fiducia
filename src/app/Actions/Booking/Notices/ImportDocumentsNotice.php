<?php

namespace App\Actions\Booking\Notices;

use App\Actions\Booking\Documents\BillingInstructionPdf;
use App\Actions\Booking\ShipmentDocuments\MblNotice;
use App\Actions\CotacaoImpo\QuotationPdf;
use App\Actions\Notices\BookingTags;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\CotacaoImpo;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * enviaDocumentosImpo (cron do legado): para cada importação com arquivo de frete de compra e ainda não enviada (cadastrada depois
 * de 14/07/2016), manda à equipe da importação o arquivo, a cotação da importação (se houver) e a billing instruction, e grava o
 * dia do envio em envio_documentos_impo.
 *
 * Diferenças do legado: o dia do envio só é gravado se o e-mail saiu (o legado gravava antes, e uma falha de envio perdia a
 * reserva), e o PDF da cotação é gerado na hora, sem passar pela reimportação das matrizes nem ficar gravado em disco.
 */
class ImportDocumentsNotice
{
    private const SINCE = '2016-07-14';

    /** @return int reservas enviadas */
    public function send(): int
    {
        if (! Notice::ImportDocuments->enabled()) {
            return 0;
        }

        $bookings = Embarque::query()
            ->with(['cliente', 'exportador', 'shipmentFiles' => fn ($query) => $query->where('ref_file_type', EmbEmbarqueFile::PURCHASE_FREIGHT)->with('file')])
            ->where('impor_expor', 'i')
            ->whereNull('envio_documentos_impo')
            ->where('dteCadastro', '>', self::SINCE)
            ->whereHas('shipmentFiles', fn (Builder $query) => $query->where('ref_file_type', EmbEmbarqueFile::PURCHASE_FREIGHT))
            ->orderBy('embarque_id')
            ->get();

        return $bookings->filter(fn (Embarque $booking) => $this->sendBooking($booking))->count();
    }

    private function sendBooking(Embarque $booking): bool
    {
        $attachments = [];
        $temporary = [];

        try {
            foreach ($booking->shipmentFiles as $file) {
                $name = $file->file?->name;

                if (filled($name) && Storage::disk('tracking_uploads')->exists("docs_emb/{$name}")) {
                    $attachments[Storage::disk('tracking_uploads')->path("docs_emb/{$name}")] = $name;
                }
            }

            if ($booking->cotacao_impo_id && $quotation = CotacaoImpo::find($booking->cotacao_impo_id)) {
                $attachments[$temporary[] = $this->temporaryFile(app(QuotationPdf::class)->render($quotation)->Output('', 'S'))] = "cotacao_importacao_{$booking->booking}_.pdf";
            }

            $attachments[$temporary[] = $this->temporaryFile(app(BillingInstructionPdf::class)->render($booking)->Output('', 'S'))] = "billing_instruction_{$booking->booking}_.pdf";

            [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ImportDocuments, [
                ...app(BookingTags::class)($booking->getKey()),
                'cliente' => $booking->cliente?->nome,
                'invoice' => $booking->invoice,
                'exportador' => $booking->exportador?->nome,
                'logo' => MblNotice::logo(),
            ]);

            $sent = app(SendNoticeMail::class)($subject, $html, Notice::ImportDocuments->recipients(), attachments: $attachments);
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            array_map('unlink', $temporary);
        }

        $sent && Embarque::query()->whereKey($booking->getKey())->update(['envio_documentos_impo' => today()->toDateString()]);

        return $sent;
    }

    private function temporaryFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, $content);

        return $path;
    }
}
