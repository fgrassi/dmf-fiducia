<?php

namespace App\Actions\Cobranca\Nfse;

use App\Actions\Cobranca\Boleto\IssueBoleto;
use App\Actions\Cobranca\Documents\ChargeRecipients;
use App\Actions\Cobranca\Documents\InstructionPdf;
use App\Actions\Cobranca\Recalculation\ChargeRates;
use App\Enums\Alert;
use App\Models\FinCharges;
use App\Models\FinChargesNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * notificarAutorizacaoSePendente + Cobranca::enviarEmailNfseAutorizadasLote (legado): quando as NFS-e da IC
 * sem e-mail ficam finais, envia um e-mail com XML + DANFSe das autorizadas e marca email_enviado_at.
 * Armador que não recalcula recebe o e-mail unificado com a Instrução de Cobrança; cliente em FinClientsException
 * (sem recálculo manual) só gera e-mail para o financeiro.
 */
class SendAuthorizationEmail
{
    public function __construct(
        private NfseApi $api,
        private ChargeRecipients $recipients,
        private IssueBoleto $boleto,
    ) {}

    public function __invoke(FinCharges $charge): void
    {
        $pending = FinChargesNfse::where('ref_charge', $charge->id)->whereNull('email_enviado_at')->orderBy('fin_charges_nfse_id')->get();

        // uma nota: só autorizada; várias: espera todas ficarem finais
        if ($pending->isEmpty()
            || ($pending->count() === 1 && $pending->first()->status !== 'autorizada')
            || $pending->contains(fn ($n) => ! in_array($n->status, FinChargesNfse::FINAL_STATUSES, true))) {
            return;
        }

        try {
            $authorized = $pending->where('status', 'autorizada')->values();

            if ($authorized->isNotEmpty() && ! $this->send($charge, $authorized->all())) {
                return;
            }

            $pending->each(fn ($n) => $n->forceFill(['email_enviado_at' => now(), 'updated_at' => now()])->save());
        } catch (Throwable $e) {
            report($e); // como no legado, não interrompe status/baixa
        }
    }

    /**
     * E-mail com XML + DANFSe das notas (e a IC, para o armador que não recalcula). Também usado após o recálculo, com notas já enviadas.
     *
     * @param  list<FinChargesNfse>  $nfses
     */
    public function send(FinCharges $charge, array $nfses): bool
    {
        if (! NfseApi::configured()) {
            return false;
        }

        $e = $charge->embarque;
        $bl = $charge->ref_bl ? DB::table('bl')->where('bl_id', $charge->ref_bl)->first() : null;
        $reference = trim((string) ($bl?->dmf_ref ?: $e->invoice)) ?: '—';
        $attachments = [];
        $notes = [];

        foreach ($nfses as $nfse) {
            if (! $nfse->publicConsultationUrl() || blank($nfse->nfse_uuid)) {
                return false;
            }

            $xml = $this->api->xml($nfse->nfse_uuid);
            $pdf = $this->api->pdf($nfse->nfse_uuid);

            if (! $xml['ok'] || $xml['raw'] === '' || ! $pdf['ok'] || ! str_starts_with($pdf['raw'], '%PDF')) {
                return false;
            }

            $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $nfse->id_externo);
            $attachments[] = ['data' => $xml['raw'], 'name' => "nfse-{$base}.xml", 'mime' => 'application/xml'];
            $attachments[] = ['data' => $pdf['raw'], 'name' => "danfse-{$base}.pdf", 'mime' => 'application/pdf'];
            $notes[] = ['reference' => $reference, 'key' => $nfse->chave_acesso, 'url' => $nfse->publicConsultationUrl(), 'value' => $nfse->valor_servicos];
        }

        $client = DB::table('pessoa')->where('pessoa_id', ChargeRates::clientId($e))->first(['nome', 'razao_social']);
        $plural = count($nfses) > 1;
        $type = (int) $charge->ref_type !== 1 ? ' - '.mb_strtoupper((string) $charge->type?->name) : '';
        $recalculated = DB::table('fin_charges_log')->where('ref_charge', $charge->id)->where('acao', 'recalculo')->exists();
        $inException = DB::table('fin_clients_exception')->where('ref_client', $e->cliente_id)->exists()
            && ! $recalculated && ! EmissionGroups::carrierDoesNotRecalculate($e);
        $withInstruction = EmissionGroups::issuedWithInstruction($e);
        $boletos = [];

        // boleto automático junto com a IC e a NFS-e (não repete o já emitido)
        if ($withInstruction) {
            $this->boleto->automatic($charge);
            $boletos = InstructionPdf::boletoFiles($charge);
        }

        $ic = $withInstruction ? $this->instructionFile($charge) : null;

        if ($ic) {
            $attachments[] = $ic;
        }

        array_push($attachments, ...$boletos);

        $values = [
            's' => $plural ? 's' : '',
            'tipo' => $type,
            'invoice' => preg_replace("/\r?\n/m", ' ', (string) $e->invoice),
            'cliente' => $client ? ($client->razao_social ?: $client->nome) : '',
            'notas' => $this->notesHtml($notes),
        ];

        if ($withInstruction) {
            $sections = InstructionEmailSections::build($charge, $inException);
            $values += [
                'saudacao' => $sections['exception'] ? '' : '<tr><td><font face="Arial"><strong>Prezado Cliente,</strong></font></td></tr>',
                'secoes' => view('mail.cobranca.partials.instruction-sections', ['sections' => $sections])->render(),
                'anexos' => ($plural
                    ? 'Em anexo também encontram-se as NFS-e autorizadas (XML e PDF DANFSe) referentes ao processo abaixo.<br/>'
                    : 'Em anexo também encontra-se a NFS-e autorizada (XML e PDF DANFSe) referente ao processo abaixo.<br/>')
                    .($ic ? 'A Instrução de Cobrança (IC) segue em anexo juntamente com a(s) nota(s).<br/>' : '')
                    .match (true) {
                        count($boletos) > 1 => 'Os boletos bancários também seguem em anexo.<br/>',
                        count($boletos) === 1 => 'O boleto bancário também segue em anexo.<br/>',
                        default => '',
                    },
            ];
        } else {
            $values += [
                'introducao' => $plural
                    ? 'Seguem as NFS-e autorizadas referentes ao pagamento do processo abaixo.'
                    : 'Segue a NFS-e autorizada referente ao pagamento do processo abaixo.',
                'anexos' => $plural
                    ? 'Os XMLs e os PDFs DANFSe das notas seguem em anexo.'
                    : 'O XML e o PDF DANFSe da nota seguem em anexo.',
            ];
        }

        // exceção de cliente: só o financeiro recebe (sem os contatos do cliente)
        (($withInstruction ? Alert::NfseAuthorizedWithInstruction : Alert::NfseAuthorized))->sendTemplate(
            $values,
            $e->getKey(),
            function ($mail) use ($attachments) {
                $mail->from(ChargeRecipients::COLLECTION_EMAIL, 'DMF Logistics do Brasil - Setor de Cobrança');

                foreach ($attachments as $a) {
                    isset($a['path'])
                        ? $mail->attach($a['path'], ['as' => $a['name']])
                        : $mail->attachData($a['data'], $a['name'], ['mime' => $a['mime']]);
                }
            },
            $inException ? [] : array_keys(($this->recipients)($charge)),
        );

        return true;
    }

    /** Dados de cada NFS-e (referência, chave, link de validação e valor) no mesmo HTML do legado. */
    private function notesHtml(array $notes): string
    {
        return collect($notes)->map(fn ($n) => '<br/>Referência DMF: <strong>'.e($n['reference']).'</strong><br/>'
            .(filled($n['key']) ? 'Chave de acesso: <strong>'.e($n['key']).'</strong><br/>' : '')
            .'Link de validação: <a href="'.e($n['url']).'">'.e($n['url']).'</a><br/>'
            .($n['value'] !== null && $n['value'] !== '' ? 'Valor: <strong>R$ '.number_format((float) $n['value'], 2, ',', '.').'</strong><br/>' : ''))->implode('');
    }

    /** resolverArquivoIcCobranca: PDF da IC mais recente (cmn_files "ic…") que exista em uploads/cobranca. */
    private function instructionFile(FinCharges $charge): ?array
    {
        $disk = Storage::disk('tracking_uploads');
        $name = DB::table('fin_charges_files as x')->join('cmn_files as f', 'f.id', '=', 'x.ref_file')
            ->where('x.ref_charge', $charge->id)->where('f.name', 'like', 'ic%')->orderByDesc('x.id')->pluck('f.name')
            ->first(fn ($n) => $disk->exists("cobranca/{$n}.pdf"));

        return $name ? ['path' => $disk->path("cobranca/{$name}.pdf"), 'name' => "{$name}.pdf"] : null;
    }
}
