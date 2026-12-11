<?php

namespace App\Http\Controllers\Api;

use App\Actions\Booking\Notes\GenerateNotePdf;
use App\Enums\NoteType;
use App\Http\Controllers\Controller;
use App\Models\CmnFile;
use App\Models\EmbEmbarqueFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * cron/getEmbarqueFile, getDebitNote e getCreditNote (legado): os arquivos que os links do JSON dos parceiros baixam. O legado servia
 * qualquer arquivo pelo uid (sha1 do id, adivinhável); aqui os links são assinados (rota com middleware `signed`).
 */
class PartnerFileController extends Controller
{
    public function bookingFile(string $uid): StreamedResponse
    {
        $file = CmnFile::query()->where('uid', $uid)->whereIn('id', EmbEmbarqueFile::query()->select('ref_file'))->firstOrFail();

        return $this->download("docs_emb/{$file->name}", $file->name);
    }

    public function debitNote(string $uid): StreamedResponse
    {
        return $this->note(NoteType::Debit, $uid);
    }

    public function creditNote(string $uid): StreamedResponse
    {
        return $this->note(NoteType::Credit, $uid);
    }

    private function note(NoteType $type, string $uid): StreamedResponse
    {
        $file = CmnFile::query()->where('uid', $uid)->whereIn('id', DB::table($type->table())->select('ref_file'))->firstOrFail();

        return $this->download(GenerateNotePdf::path($type, $file->name), "{$file->name}.pdf");
    }

    private function download(string $path, string $name): StreamedResponse
    {
        $disk = Storage::disk('tracking_uploads');
        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $name);
    }
}
