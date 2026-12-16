<?php

namespace App\Actions\Booking\ShippingInstruction;

use App\Actions\PaymentOrders\PayOrdersByReceipt;
use App\Models\CmnFile;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\FinPaymentOrder;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * saveDocs (legado): guarda o arquivo em uploads/docs_emb como "emb_<reserva>_<nome>" (o nome enviado só perde os caracteres
 * especiais), cria o cmn_files e liga à reserva. Com `$instruction` (ctr_instr = 1) é arquivo da instrução de embarque; sem, é um
 * documento de embarque (que aceita também e-mails salvos). Comprovante de pagamento do armador exige o banco pagador e dá
 * baixa nas ordens da reserva.
 *
 * Diferença do legado, por segurança: nome já usado ganha um sufixo. O legado sobrescrevia, e o registro antigo (até um MBL
 * aprovado) passava a apontar para o conteúdo novo.
 */
class AddInstructionFile
{
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'zip'];

    public const DOCUMENT_EXTENSIONS = [...self::EXTENSIONS, 'msg', 'eml'];

    public function __invoke(Embarque $booking, int $typeId, UploadedFile $file, ?int $userId, bool $instruction = true, string $subject = 'Documento Anexo a Reserva', ?int $payerBankId = null): EmbEmbarqueFile
    {
        $isReceipt = $typeId === EmbEmbarqueFile::PAYMENT_RECEIPT;

        if ($isReceipt && ! FinPaymentOrder::isPayerBank($payerBankId)) {
            throw new DomainException('Informe o banco pagador para anexar o comprovante de pagamento.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($extension, $instruction ? self::EXTENSIONS : self::DOCUMENT_EXTENSIONS, true), 422, 'Tipo de arquivo não aceito.');

        $clean = preg_replace('/[^A-Za-z0-9-._\-]/', '', str_replace(' ', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)));
        $base = 'emb_'.preg_replace('/[^A-Za-z0-9-._\-]/', '', str_replace(' ', '_', (string) $booking->booking)).'_'.($clean !== '' ? $clean : 'arquivo');
        $name = $this->freeName($base, $extension);

        Storage::disk('tracking_uploads')->putFileAs('docs_emb', $file, $name);

        return DB::transaction(function () use ($booking, $typeId, $name, $userId, $instruction, $subject, $isReceipt, $payerBankId) {
            $stored = (new CmnFile)->forceFill(['uid' => 1, 'name' => $name, 'created_at' => now()->toDateString(), 'created_by' => $userId]);
            $stored->save();
            $stored->forceFill(['uid' => sha1((string) $stored->getKey()), 'subject' => $subject])->save();

            if ($isReceipt) {
                app(PayOrdersByReceipt::class)((int) $booking->getKey(), now()->toDateString(), $payerBankId);
            }

            return tap((new EmbEmbarqueFile)->forceFill([
                'ref_embarque' => $booking->getKey(),
                'ref_file' => $stored->getKey(),
                'ref_file_type' => $typeId,
                'ctr_instr' => $instruction ? 1 : null,
            ]))->save();
        });
    }

    /** Confere o disco e o cadastro: um registro cujo arquivo sumiu também não pode ganhar outro conteúdo. */
    private function freeName(string $base, string $extension): string
    {
        $taken = fn (string $name) => Storage::disk('tracking_uploads')->exists("docs_emb/{$name}") || CmnFile::query()->where('name', $name)->exists();
        $name = "{$base}.{$extension}";

        for ($copy = 2; $taken($name); $copy++) {
            $name = "{$base}_{$copy}.{$extension}";
        }

        return $name;
    }
}
