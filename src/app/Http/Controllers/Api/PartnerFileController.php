<?php

namespace App\Http\Controllers\Api;

use App\Actions\Booking\Notes\GenerateNotePdf;
use App\Enums\NoteType;
use App\Http\Controllers\Controller;
use App\Models\CmnFile;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * cron/getEmbarqueFile, getDebitNote e getCreditNote (legado): os arquivos que os links do JSON dos parceiros baixam. O legado servia
 * qualquer arquivo pelo uid (sha1 do id, adivinhável); aqui os links são assinados, com validade, e só servem arquivos de MBL/HBL e
 * notas ativas das reservas não canceladas do representante que consultou (middleware `signed`).
 */
class PartnerFileController extends Controller
{
    private const MBL_FILE_TYPE = 3;

    private const HBL_FILE_TYPE = 1;

    public function bookingFile(Request $request, string $uid): StreamedResponse
    {
        $file = CmnFile::query()
            ->where('uid', $uid)
            ->whereIn('id', EmbEmbarqueFile::query()
                ->select('ref_file')
                ->whereIn('ref_file_type', [self::MBL_FILE_TYPE, self::HBL_FILE_TYPE])
                ->whereIn('ref_embarque', $this->bookings($request)))
            ->firstOrFail();

        return $this->download("docs_emb/{$file->name}", $file->name);
    }

    public function debitNote(Request $request, string $uid): StreamedResponse
    {
        return $this->note($request, NoteType::Debit, $uid);
    }

    public function creditNote(Request $request, string $uid): StreamedResponse
    {
        return $this->note($request, NoteType::Credit, $uid);
    }

    private function note(Request $request, NoteType $type, string $uid): StreamedResponse
    {
        $file = CmnFile::query()
            ->where('uid', $uid)
            ->whereIn('id', DB::table($type->table())->select('ref_file')->where('status', 1)->where('ref_agente', (int) $request->query('rep'))->whereIn('ref_embarque', $this->bookings($request)))
            ->firstOrFail();

        return $this->download(GenerateNotePdf::path($type, $file->name), "{$file->name}.pdf");
    }

    /** As reservas não canceladas do representante que consultou o web service (o `rep` do link assinado). */
    private function bookings(Request $request): Builder
    {
        return Embarque::query()->select('embarque_id')->where('pessoa_id_representante', (int) $request->query('rep'))->where('finalizado', '<>', 'c');
    }

    private function download(string $path, string $name): StreamedResponse
    {
        $disk = Storage::disk('tracking_uploads');
        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $name);
    }
}
