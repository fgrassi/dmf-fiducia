<?php

namespace App\Actions\Booking\ShipmentDocuments;

use App\Actions\Notices\SendNoticeMail;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\Porto;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * booking/enviarPreAdvise (legado), "Pré-Aviso" da exportação: aos contatos autorizados do agente, com o MBL, os arquivos dos tipos 8
 * e 9 e o House BL mais novo de cada BL. Uma vez por reserva (emb_pre_advise).
 *
 * Diferenças do legado: o envio só é registrado depois que o e-mail sai (o legado gravava antes, e uma falha impedia reenviar), os
 * valores vão escapados, data em branco sai em branco (o legado mandava Jan-01-1970) e o XML do embarque que ia junto para a BEE
 * Logistics não é gerado.
 */
class SendPreAdvise
{
    private const SENDER = 'preadvise@dmflog.com.br';

    /** MBL e os tipos 8 e 9; o House BL entra pela lista dos mais novos. */
    private const ATTACHED_TYPES = [3, 8, 9];

    public function __construct(private SendNoticeMail $send) {}

    public static function sentAt(Embarque $booking): ?string
    {
        return DB::table('emb_pre_advise')->where('ref_embarque', $booking->getKey())->orderBy('id')->value('created_at');
    }

    /** O legado só oferece o envio na exportação que já tem algum documento. */
    public static function allows(Embarque $booking): bool
    {
        return $booking->impor_expor === 'e'
            && self::sentAt($booking) === null
            && ShipmentDocuments::listing(EmbEmbarqueFile::query()->where('ref_embarque', $booking->getKey()), $booking)->exists();
    }

    /** @return list<string> e-mails dos contatos autorizados do agente, da exportação ou das duas operações */
    public static function recipients(Embarque $booking): array
    {
        return DB::table('agente_contato')
            ->where('ref_pessoa', $booking->pessoa_id_representante)
            ->where('autorizado', 1)
            ->whereIn('operacao', ['e', 'a'])
            ->orderBy('id')
            ->pluck('email')
            ->map(fn (?string $email) => trim((string) $email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /** @throws DomainException regra @throws RuntimeException o e-mail não saiu */
    public function __invoke(Embarque $booking, User $user, string $notes = ''): void
    {
        ShipmentDocuments::authorize($booking, $user);
        throw_unless(self::allows($booking), DomainException::class, 'O pré-aviso desta reserva já foi enviado ou ainda não há documentos.');

        $files = EmbEmbarqueFile::with('file')
            ->where('ref_embarque', $booking->getKey())
            ->where(fn ($query) => $query->whereIn('ref_file_type', self::ATTACHED_TYPES)->orWhereIn('id', ShipmentDocuments::latestHouseBls($booking)))
            ->orderBy('id')
            ->get();

        $sent = ($this->send)(
            'DMF Logistics: PRE-ADVISE '.$this->name('navio', 'navio_id', $booking->navio_id)." - {$booking->house_bl} - {$booking->booking}",
            $this->html($booking, $notes),
            // Como no legado, a própria caixa do pré-aviso recebe a cópia, mesmo sem contato no agente.
            [self::SENDER, ...self::recipients($booking)],
            from: self::SENDER,
            attachments: ShipmentDocuments::attachments($files),
        );

        throw_unless($sent, RuntimeException::class, 'Falha ao enviar o e-mail.');

        DB::table('emb_pre_advise')->insert(['ref_embarque' => $booking->getKey(), 'obs' => $notes, 'created_at' => today()->toDateString()]);
    }

    private function html(Embarque $booking, string $notes): string
    {
        $date = fn (?string $value) => filled($value) && ! str_starts_with($value, '0000') ? Carbon::parse($value)->format('M-d-Y') : '';
        $port = fn (mixed $id) => Porto::find($id)?->label;

        $rows = collect([
            // O legado mostra a saída efetiva como ETD.
            'ETD' => $date($booking->saida_efetiva),
            'ETA' => $date($booking->chegada_prevista),
            'Vessel' => $this->name('navio', 'navio_id', $booking->navio_id),
            'Ss Line' => $this->name('armador', 'armador_id', $booking->armador_id),
            'Shipper' => $this->name('pessoa', 'pessoa_id', $booking->pessoa_id_cliente),
            'C/nee' => $this->name('pessoa', 'pessoa_id', $booking->pessoa_id_importador),
            'Port of Loading' => $port($booking->porto_origem_id),
            'Port of Discharge' => $port($booking->porto_destino_id),
            'HBL' => $booking->house_bl,
            'MBL' => $booking->master_bl,
            'Freight' => $this->name('incoterm', 'incoterm_id', $booking->incoterm_id),
        ])->map(fn (mixed $value, string $label) => "<tr><td>{$label}:</td><td>".e((string) $value).'</td></tr>')->implode('');

        return '<table width="840" bgcolor="#FFFFFF" style="font-family: Arial">'
            .'<tr><td colspan="2">Please be informed about the following shipment:</td></tr>'
            .$rows
            .'<tr><td colspan="2"><p><br/>You have to check local charges with your local representative of the ss line. If there are any fees which are not mentioned/considered in our debit/credit note these have to be charged from c/nee.</p>'
            .'<p><br/>If you need further information or clarification please do not hesitate to contact us.</p>'
            .'<p>'.nl2br(e($notes)).'</p></td></tr>'
            .'<tr><td colspan="2">Best regards,<br/> Documents and Operations</td></tr>'
            .'<tr bgcolor="#640000"><td colspan="2" align="center" style="color: white">DMF Logistics do Brasil LTDA</td></tr>'
            .'</table>';
    }

    private function name(string $table, string $key, mixed $id): string
    {
        return $id ? (string) DB::table($table)->where($key, $id)->value('nome') : '';
    }
}
