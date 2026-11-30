<?php

namespace App\Actions\Booking\ShipmentDocuments;

use App\Actions\Booking\BookingLog;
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
 * booking/enviarBls (legado): "Enviar Cópia HBL/MBL" na exportação (House BL ao draft e ao despachante do cliente) e "Enviar HBL/MBL
 * para desconsolidação" na importação (BLs, ou os documentos do aéreo, à importação da DMF e ao despachante DMF). Uma vez por reserva
 * (emb_bl_control), com registro no rastreamento.
 *
 * Diferenças do legado: as travas da tela (contato do despachante e MBL aprovado) valem no servidor, o envio sem nenhum arquivo é
 * recusado, o envio só é registrado depois que o e-mail sai e os valores vão escapados.
 */
class SendBlCopies
{
    private const EXPORT_COPY = 'draft@dmflog.com.br';

    private const EXPORT_SENDER = 'documentacao@dmflog.com.br';

    private const AIR_IMPORT = 'importacao@dmflog.com.br';

    private const SEA_IMPORT = ['docimportacao@dmflog.com.br', 'docimp3@dmflog.com.br'];

    /** MAWB, HAWB, Proforma Invoice, Packing List e Manifesto. */
    private const AIR_TYPES = [8, 9, 10, 14, 20];

    public function __construct(private SendNoticeMail $send, private BookingLog $log) {}

    public static function sentAt(Embarque $booking): ?string
    {
        return DB::table('emb_bl_control')->where('ref_embarque', $booking->getKey())->orderBy('id')->value('created_at');
    }

    /**
     * getContatosDesconsolidacao (legado): na exportação, o despachante do cliente que recebe avisos; na importação, os contatos de
     * desconsolidação do despachante DMF.
     *
     * @return list<string>
     */
    public static function recipients(Embarque $booking): array
    {
        $emails = $booking->impor_expor === 'e'
            ? DB::table('despachante')->where('despachante_id', $booking->despachante_id)->where('receber_avisos', 's')->pluck('email')
            : DB::table('despachante_contato')->where('ref_despachante', $booking->despachante_dmf_id)->where('tipo', 'd')->where('status', 1)->orderBy('id')->pluck('email');

        return $emails
            ->map(fn (?string $email) => trim((string) $email))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /** @throws DomainException regra @throws RuntimeException o e-mail não saiu */
    public function __invoke(Embarque $booking, User $user, string $notes = ''): void
    {
        $export = $booking->impor_expor === 'e';
        $air = $booking->tipo_embarque === 'a';

        ShipmentDocuments::authorize($booking, $user);
        throw_if(self::sentAt($booking) !== null, DomainException::class, 'Os documentos desta reserva já foram enviados.');
        $contacts = self::recipients($booking);
        throw_if($contacts === [], DomainException::class, 'Nenhum contato para receber os documentos foi encontrado. Gentileza revisar os contatos do Despachante.');
        throw_if(! $export && ShipmentDocuments::hasUnapprovedMbl($booking), DomainException::class, 'Não foi possível enviar. MBL não aprovado.');

        $types = match (true) {
            $export => [ShipmentDocuments::HOUSE_BL],
            $air => self::AIR_TYPES,
            default => [ShipmentDocuments::HOUSE_BL, ShipmentDocuments::MASTER_BL],
        };
        $files = EmbEmbarqueFile::with('file')->where('ref_embarque', $booking->getKey())->whereIn('ref_file_type', $types)->orderBy('id')->get();
        throw_if($files->isEmpty(), DomainException::class, 'Nenhum documento para enviar. Anexe os BLs antes.');

        [$from, $internal] = match (true) {
            $export => [self::EXPORT_SENDER, [self::EXPORT_COPY]],
            $air => [self::AIR_IMPORT, [self::AIR_IMPORT]],
            default => [self::SEA_IMPORT[0], self::SEA_IMPORT],
        };

        $client = DB::table('pessoa')->where('pessoa_id', $booking->cliente_id)->first(['nome', 'cnpj']);
        $subject = $export
            ? "DMF Logistics: {$booking->booking} - ".($client ? "{$client->nome} ({$client->cnpj})" : '')
            : "[DMF] DESCONSOLIDAÇÃO: {$booking->booking} - ".DB::table('pessoa')->where('pessoa_id', $booking->pessoa_id_importador)->value('nome');

        $arrival = filled($booking->chegada_prevista) && ! str_starts_with($booking->chegada_prevista, '0000')
            ? Carbon::parse($booking->chegada_prevista)->format('d/m/Y')
            : '';
        $port = e((string) Porto::find($booking->porto_destino_id)?->label);
        $broker = e((string) DB::table('despachante')->where('despachante_id', $booking->despachante_id)->value('nome'));
        $observation = nl2br(e($notes));

        $sent = ($this->send)(
            $subject,
            '<table width="840" bgcolor="#FFFFFF" style="font-family: Arial"><tr><td>'
                .'<p>'.($air && ! $export ? 'Em anexo cópia dos AWBs originais referentes à essa reserva.' : 'Em anexo cópia BLs originais referentes à essa reserva.').'</p>'
                ."<p>Previsão de chegada em {$port} em {$arrival}</p><p>Customer Broker: {$broker}</p><p>{$observation}</p></td></tr>"
                .'<tr bgcolor="#640000"><td align="center" style="color: white">DMF Logistics do Brasil LTDA</td></tr></table>',
            array_values(array_unique([...$internal, ...$contacts])),
            from: $from,
            attachments: ShipmentDocuments::attachments($files),
        );

        throw_unless($sent, RuntimeException::class, 'Falha ao enviar o e-mail.');

        DB::table('emb_bl_control')->insert(['ref_embarque' => $booking->getKey(), 'obs' => $notes, 'created_at' => today()->toDateString()]);

        $this->log->track(
            $booking->getKey(),
            'Enviado: Documentos de Embarque',
            "<h3>Dados do Envio de BLs</h3> <p>Chegada Prevista: {$arrival}</p><p>Porto de destino: {$port}</p><p>Customer Broker: {$broker}</p><p>Observação: {$observation}</p>",
            $user->getKey(),
            'e',
        );
    }
}
