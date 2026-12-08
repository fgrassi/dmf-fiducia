<?php

namespace App\Actions\Booking\Notes;

use App\Enums\Alert;
use App\Enums\NoteType;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * executeEnviarDebitNote / executeEnviarCreditNote (legado): manda o último PDF gerado da nota ao financeiro e, na
 * exportação, aos contatos autorizados do agente; marca a nota como enviada (`status` = 1). Para os agentes que recebem
 * em euro (2747, 12485, 12484, 3586) com a nota ainda em dólar, o e-mail vai só ao financeiro pedindo a conversão, sem PDF,
 * e a nota também fica marcada como enviada (como o legado). O débito registra o envio no rastreamento; o crédito, não.
 * Texto e destinatários fixos vêm de Alert (tela Avisos por e-mail). Diferenças do legado: com o alerta desligado a nota não é
 * enviada nem marcada como enviada, e o contato do agente entra no Para sem o nome de exibição.
 */
class SendNote
{
    private const EURO_AGENTS = [2747, 12485, 12484, 3586];

    public function __construct(private NoteTracking $tracking) {}

    /** @throws DomainException */
    public function __invoke(NoteType $type, int $noteId, int $userId): void
    {
        $note = DB::table($type->table())->find($noteId);
        $booking = DB::table('embarque')->where('embarque_id', $note->ref_embarque)->first();
        $needsConversion = in_array((int) $note->ref_agente, self::EURO_AGENTS, true) && (int) $note->moeda_id !== ConvertNoteToEuro::EURO;
        $label = strtoupper($type->label());

        $alert = match (true) {
            $needsConversion => Alert::NoteConversion,
            $type === NoteType::Credit => Alert::CreditNote,
            default => Alert::DebitNote,
        };

        throw_unless($alert->enabled(), DomainException::class, 'O envio deste e-mail está desligado em Avisos por e-mail.');

        $attachment = $needsConversion ? null : $this->attachment($type, $note);
        $contacts = $needsConversion || $booking->impor_expor !== 'e'
            ? []
            : DB::table('agente_contato')
                ->where('ref_pessoa', $note->ref_agente)
                ->where('autorizado', 1)
                ->whereIn('operacao', ['e', 'a'])
                ->pluck('email')
                ->all();

        $alert->sendTemplate(
            [...$this->values($booking), 'nota' => $label, 'tipo_nota' => $type->label(), 'numero' => $note->name],
            $booking->embarque_id,
            function ($mail) use ($attachment) {
                $mail->from('system@dmflog.com.br', 'DMF Logistics');

                if ($attachment) {
                    $mail->attach($attachment['path'], ['as' => $attachment['name']]);
                }
            },
            $contacts,
        );

        DB::transaction(function () use ($type, $noteId, $userId) {
            if ($type === NoteType::Debit) {
                $this->tracking->note($type, $noteId, 'e', $userId);
            }

            DB::table($type->table())->where('id', $noteId)->update(['status' => 1]);
        });
    }

    /** @return array{path: string, name: string} @throws DomainException */
    private function attachment(NoteType $type, object $note): array
    {
        $name = $note->ref_file ? (string) DB::table('cmn_files')->where('id', $note->ref_file)->value('name') : '';
        $disk = Storage::disk('tracking_uploads');
        $path = GenerateNotePdf::path($type, $name);

        if ($name === '' || ! $disk->exists($path)) {
            throw new DomainException('Gere o PDF da nota antes de enviar.');
        }

        return ['path' => $disk->path($path), 'name' => "{$name}.pdf"];
    }

    private function vessel(object $booking): string
    {
        return (string) ($booking->navio_id ? DB::table('navio')->where('navio_id', $booking->navio_id)->value('nome') : '');
    }

    /** @return array<string, string> */
    private function values(object $booking): array
    {
        $person = fn ($id) => (string) DB::table('pessoa')->where('pessoa_id', $id)->value('nome');
        $port = fn ($id) => ($row = $id ? DB::table('porto as p')->leftJoin('paises as c', 'c.paises_id', '=', 'p.ref_pais')->where('p.porto_id', $id)->first(['p.nome', 'c.nome as country']) : null)
            ? "{$row->nome} ({$row->country})"
            : '';
        $date = fn (?string $value) => filled($value) ? Carbon::parse($value)->format('M-d-Y') : '';

        return [
            'etd' => $date($booking->saida_efetiva),
            'eta' => $date($booking->chegada_prevista),
            'navio' => $this->vessel($booking),
            'shipper' => $person($booking->pessoa_id_cliente),
            'importador' => $person($booking->pessoa_id_importador),
            'porto_origem' => $port($booking->porto_origem_id),
            'porto_destino' => $port($booking->porto_destino_id),
            'frete' => (string) DB::table('incoterm')->where('incoterm_id', $booking->incoterm_id)->value('nome'),
        ];
    }
}
