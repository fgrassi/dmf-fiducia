<?php

namespace App\Actions\Booking\FreightInvoice;

use App\Actions\Notices\BookingTags;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\AlertaInvoiceAgente;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * cron/avisoInvoiceAgenteImpo (legado): uma vez por dia pede aos contatos do agente de origem a freight invoice das importações
 * marítimas abertas (menos Free Hand) com ocean freight PP ou PA, já com BL e ainda sem a invoice. O link do e-mail abre a página
 * de upload; do 4º envio em diante a importação vai em cópia.
 *
 * Diferenças do legado: os contatos vão no Para (o legado mandava todos em cópia, sem Para) e o envio só é contado quando o
 * e-mail sai.
 */
class RequestAgentInvoice
{
    /** emb_embarque_files_types: House BL e Master BL. */
    private const BL_TYPES = [1, 3];

    /** regra_despesa_cobranca "Ocean Freight" da importação marítima. */
    private const OCEAN_FREIGHT_RULE = 4;

    private const FIRST_COPIED_SENDING = 4;

    private const BILLING = ['p' => 'PP', 'a' => 'PA'];

    private const SYSTEM = 'system@dmflog.com.br';

    private const IMPORT = 'importacao@dmflog.com.br';

    public function __construct(private BookingTags $tags, private RenderNoticeEmail $render, private SendNoticeMail $send) {}

    /** @return int pedidos enviados */
    public function __invoke(): int
    {
        if (! Notice::AgentFreightInvoice->enabled()) {
            return 0;
        }

        return $this->bookings()->filter(fn (Embarque $booking) => $this->request($booking))->count();
    }

    /** Documento de embarque (fora da instrução) de um dos tipos. */
    public static function hasDocument(int $bookingId, array $types): bool
    {
        return DB::table('emb_embarque_files')->where(fn (Builder $q) => self::documents($q, $types))->where('ref_embarque', $bookingId)->exists();
    }

    private static function documents(Builder $query, array $types): Builder
    {
        return $query->whereIn('ref_file_type', $types)->where(fn (Builder $q) => $q->whereNull('ctr_instr')->orWhere('ctr_instr', '<>', '1'));
    }

    /** @return Collection<int, Embarque> */
    private function bookings(): Collection
    {
        $files = fn (array $types) => fn (Builder $q) => self::documents($q->from('emb_embarque_files'), $types)
            ->whereColumn('emb_embarque_files.ref_embarque', 'embarque.embarque_id');

        return Embarque::query()
            ->where('impor_expor', 'i')
            ->where('tipo_embarque', 'm')
            ->where('finalizado', 'n')
            ->where(fn ($q) => $q->whereNull('loading_type')->orWhere('loading_type', '<>', 'f'))
            ->where('pessoa_id_representante', '>', 0)
            ->whereExists(fn (Builder $q) => $this->oceanFreight($q)->whereColumn('v.ref_embarque', 'embarque.embarque_id'))
            ->whereExists($files(self::BL_TYPES))
            ->whereNotExists($files([EmbEmbarqueFile::DMF_INVOICE]))
            ->orderBy('embarque_id')
            ->get();
    }

    /** Despesas de ocean freight PP ou PA. */
    private function oceanFreight(Builder $query): Builder
    {
        return $query->from('fin_expenses_values as v')
            ->join('regra_despesa_cobranca_item as r', 'r.despesa_id', '=', 'v.ref_expense')
            ->where('r.regra_despesa_cobranca_id', self::OCEAN_FREIGHT_RULE)
            ->whereIn('v.billing', array_keys(self::BILLING));
    }

    private function request(Embarque $booking): bool
    {
        $contacts = $this->contacts($booking);

        if ($contacts->isEmpty()) {
            return false;
        }

        $alert = AlertaInvoiceAgente::query()->where('embarque_id', $booking->getKey())->first()
            ?? AlertaInvoiceAgente::forceCreate([
                'embarque_id' => $booking->getKey(),
                'token' => bin2hex(random_bytes(16)),
                'envios' => 0,
                'created_at' => now()->toDateTimeString(),
            ]);

        if (str_starts_with((string) $alert->ultimo_envio_em, today()->toDateString())) {
            return false;
        }

        [$subject, $html] = ($this->render)(Notice::AgentFreightInvoice, $this->values($booking, $alert, $contacts));

        $sent = ($this->send)(
            $subject,
            $html,
            $contacts->pluck('email')->all(),
            cc: $alert->envios + 1 >= self::FIRST_COPIED_SENDING ? Notice::AgentFreightInvoice->copies() : [],
            from: self::SYSTEM,
            fromName: 'DMF Logistics',
            replyTo: self::IMPORT,
        );

        if ($sent) {
            $now = now()->toDateTimeString();
            $alert->forceFill(['envios' => $alert->envios + 1, 'primeiro_envio_em' => $alert->primeiro_envio_em ?? $now, 'ultimo_envio_em' => $now])->save();
        }

        return $sent;
    }

    /**
     * Embarque::getContatosAgenteOrigem (legado): contatos autorizados do agente no porto de origem (sem porto vale para qualquer
     * um), fora os removidos desta reserva.
     *
     * @return Collection<int, array{name: string, email: string}>
     */
    private function contacts(Embarque $booking): Collection
    {
        return DB::table('agente_contato')
            ->where('ref_pessoa', $booking->pessoa_id_representante)
            ->where(fn (Builder $q) => $q->whereNull('porto_id')->orWhere('porto_id', 0)->orWhere('porto_id', $booking->porto_origem_id))
            ->where('autorizado', 1)
            ->whereIn('operacao', ['i', 'a'])
            ->whereIn('modal', ['m', 'b'])
            ->whereNotIn('id', DB::table('embarque_agente_contato_excluido')->where('embarque_id', $booking->getKey())->select('agente_contato_id'))
            ->orderBy('id')
            ->get(['name', 'email'])
            ->map(fn (object $c) => ['name' => trim((string) $c->name), 'email' => strtolower(trim((string) $c->email))])
            ->filter(fn (array $c) => filter_var($c['email'], FILTER_VALIDATE_EMAIL) !== false)
            ->unique('email')
            ->values();
    }

    /**
     * @param  Collection<int, array{name: string, email: string}>  $contacts
     * @return array<string, string>
     */
    private function values(Embarque $booking, AlertaInvoiceAgente $alert, Collection $contacts): array
    {
        $tags = ($this->tags)($booking->getKey());
        $names = $contacts->pluck('name')->filter();
        $link = route('freight-invoice.show', $alert->token);

        $billing = $this->oceanFreight(DB::query())
            ->where('v.ref_embarque', $booking->getKey())
            ->distinct()
            ->orderBy('v.billing')
            ->pluck('v.billing')
            ->map(fn (string $code) => self::BILLING[$code])
            ->implode(', ');

        return [
            ...$tags,
            'assunto_hbl' => trim($tags['hbl']) !== '' ? ' | HBL '.trim($tags['hbl']) : '',
            'saudacao' => $contacts->count() > 3 || $names->isEmpty() ? 'Dear all,' : 'Dear '.$names->implode(', ').',',
            'link' => $link,
            'botao' => $this->button($link),
            // o Shipper deste e-mail é o exportador (pessoa_id_cliente), não o {{shipper}} das variáveis prontas
            'exportador' => (string) $booking->exportador?->nome,
            'origem' => $this->port($booking->porto_origem_id),
            'destino' => $this->port($booking->porto_destino_id),
            'frete' => $billing,
        ];
    }

    /** "Porto (País)", como Embarque::getPortoOrigem do legado. */
    private function port(mixed $id): string
    {
        $port = DB::table('porto as p')->leftJoin('paises as c', 'c.paises_id', '=', 'p.ref_pais')->where('p.porto_id', $id)->first(['p.nome', 'c.nome as pais']);

        return $port ? "{$port->nome} ({$port->pais})" : '';
    }

    /** O botão do legado, com a versão VML que o Outlook desenha. */
    private function button(string $link): string
    {
        $href = e($link);

        return "<table cellpadding='0' cellspacing='0' border='0' align='center'><tr><td align='center'>"
            ."<!--[if mso]><v:roundrect xmlns:v='urn:schemas-microsoft-com:vml' xmlns:w='urn:schemas-microsoft-com:office:word' href='{$href}' style='height:48px;v-text-anchor:middle;width:260px;' arcsize='8%' strokecolor='#c33337' fillcolor='#c33337'><w:anchorlock/><center style='color:#ffffff;font-family:Arial,sans-serif;font-size:16px;font-weight:bold;'>Upload invoice file</center></v:roundrect><![endif]-->"
            ."<!--[if !mso]><!--><table cellpadding='14' cellspacing='0' border='0'><tr><td align='center' bgcolor='#c33337' style='background-color:#c33337;border-radius:4px;'>"
            ."<a href='{$href}' target='_blank' style='font-family:Arial,sans-serif;font-size:16px;font-weight:bold;color:#ffffff;text-decoration:none;'>&nbsp;&nbsp;Upload invoice file&nbsp;&nbsp;</a>"
            .'</td></tr></table><!--<![endif]--></td></tr></table>';
    }
}
