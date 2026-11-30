<?php

namespace App\Actions\Booking\ShipmentDocuments;

use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * booking/documentosEmbarque (legado): que arquivos da reserva a aba mostra e quais seguem em cada envio. Os da instrução de
 * embarque (ctr_instr = 1) ficam na aba própria.
 */
class ShipmentDocuments
{
    public const HOUSE_BL = 1;

    public const MASTER_BL = 3;

    /** Aprovação do MBL em cmn_files.status. */
    public const APPROVED = 's';

    /** Gravar e enviar seguem a regra da edição da reserva: usuário de uma operação só não mexe na outra. */
    public static function allowsChanges(Embarque $booking, User $user): bool
    {
        return ! $user->onlyOperation() || $user->onlyOperation() === $booking->impor_expor;
    }

    /** @throws DomainException */
    public static function authorize(Embarque $booking, User $user): void
    {
        throw_unless(self::allowsChanges($booking, $user), DomainException::class, 'Seu usuário não pode alterar documentos desta operação.');
    }

    /**
     * Na exportação, do House BL só aparece o arquivo mais novo de cada BL da reserva (o que tem o número no nome); os demais tipos
     * aparecem todos. Na importação, todos.
     */
    public static function listing(Builder $query, Embarque $booking): Builder
    {
        $query->where(fn (Builder $query) => $query->whereNull('ctr_instr')->orWhere('ctr_instr', '<>', 1));

        if ($booking->impor_expor !== 'e') {
            return $query;
        }

        return $query->where(fn (Builder $query) => $query
            ->where('ref_file_type', '<>', self::HOUSE_BL)
            ->orWhereIn($query->getModel()->getQualifiedKeyName(), self::latestHouseBls($booking)));
    }

    /** @return list<int> ids em emb_embarque_files */
    public static function latestHouseBls(Embarque $booking): array
    {
        $files = DB::table('emb_embarque_files as e')
            ->join('cmn_files as f', 'f.id', '=', 'e.ref_file')
            ->where('e.ref_embarque', $booking->getKey())
            ->where('e.ref_file_type', self::HOUSE_BL)
            ->where(fn ($query) => $query->whereNull('e.ctr_instr')->orWhere('e.ctr_instr', '<>', 1))
            ->orderBy('e.id')
            ->get(['e.id', 'f.name']);

        return DB::table('bl')->where('embarque_id', $booking->getKey())->whereNotNull('bl')->where('bl', '<>', '')->pluck('bl')
            ->map(fn (string $bl) => $files->last(fn (object $file) => str_contains(mb_strtolower($file->name), mb_strtolower($bl)))?->id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** O MBL de importação ainda não aprovado trava o envio para desconsolidação (loadHabilita). */
    public static function hasUnapprovedMbl(Embarque $booking): bool
    {
        return DB::table('emb_embarque_files as e')
            ->join('cmn_files as f', 'f.id', '=', 'e.ref_file')
            ->where('e.ref_embarque', $booking->getKey())
            ->where('e.ref_file_type', self::MASTER_BL)
            ->where(fn ($query) => $query->whereNull('e.ctr_instr')->orWhere('e.ctr_instr', '<>', 1))
            ->where('f.status', '<>', self::APPROVED)
            ->exists();
    }

    /**
     * Os anexos de um envio. O envio só acontece uma vez, então um arquivo que sumiu do disco interrompe tudo em vez de ir faltando.
     *
     * @param  Collection<int, EmbEmbarqueFile>  $files
     * @return array<string, string> caminho => nome no e-mail
     *
     * @throws DomainException
     */
    public static function attachments(Collection $files): array
    {
        $disk = Storage::disk('tracking_uploads');
        $names = $files->map(fn (EmbEmbarqueFile $file) => (string) $file->file?->name)->unique()->values();
        $missing = $names->reject(fn (string $name) => $name !== '' && $disk->exists("docs_emb/{$name}"));

        throw_if($missing->isNotEmpty(), DomainException::class, 'Arquivo não encontrado no servidor: '.$missing->implode(', ').'. Nada foi enviado.');

        return $names->mapWithKeys(fn (string $name) => [$disk->path("docs_emb/{$name}") => $name])->all();
    }
}
