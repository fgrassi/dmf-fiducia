<?php

namespace App\Actions\Partners;

use App\Actions\Booking\Notes\RecalculateNote;
use App\Enums\NoteType;
use App\Models\Bl;
use App\Models\Embarque;
use App\Models\EmbEmbarqueFile;
use App\Models\Porto;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * cron/wsBeeLogistics e wsMcLogistics (legado): o JSON que o agente (representante) BEE Logistics ou MC Logistics consulta com um token:
 * as 100 últimas reservas dele não canceladas com BL fora de "aberto", com BLs, containers, arquivos MBL/HBL e as notas de débito e de
 * crédito ativas. As notas entram na posição do BL de mesmo índice, como no legado.
 *
 * Diferenças do legado: os totais de compra e venda de cada nota são só dos itens dela (o legado acumulava os totais de todas as notas
 * anteriores, inclusive de outras reservas); reserva sem a despesa de comissão sai com comissão 0 (o legado parava com erro); o
 * incoterm sai pelo nome (o legado serializava o objeto, que ficava vazio); só entram as notas emitidas ao próprio representante; os
 * links de arquivo são assinados, valem 7 dias e só servem ao representante que consultou.
 */
class RepresentativeShipments
{
    private const LIMIT = 100;

    private const LINK_DAYS = 7;

    private const COMMISSION_EXPENSE = 239;

    private const MBL_FILE_TYPE = 3;

    private const HBL_FILE_TYPE = 1;

    public function __construct(private RecalculateNote $notes) {}

    /**
     * @param  bool  $digitsOnlyRnc  a MC Logistics recebe o RNC só com números
     * @return list<array<string, mixed>>
     */
    public function __invoke(int $representative, bool $digitsOnlyRnc = false): array
    {
        $bookings = Embarque::query()
            ->with(['armador', 'navio', 'portoOrigem.pais', 'portoDestino.pais', 'importador', 'exportador'])
            ->where('pessoa_id_representante', $representative)
            ->where('finalizado', '<>', 'c')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('bl')->whereColumn('bl.embarque_id', 'embarque.embarque_id')->whereNotNull('bl.bl')->whereNotNull('bl.status')->where('bl.status', '<>', Bl::OPEN))
            ->orderByDesc('dteCadastro')
            ->orderByDesc('embarque_id')
            ->limit(self::LIMIT)
            ->get();

        return $bookings->map(fn (Embarque $booking) => $this->booking($booking, $representative, $digitsOnlyRnc))->all();
    }

    /** @return array<string, mixed> */
    private function booking(Embarque $booking, int $representative, bool $digitsOnlyRnc): array
    {
        $data = [
            'embarque' => ['booking' => $booking->booking],
            'invoice' => $booking->invoice,
            'consignee' => $booking->importador?->nome,
            'shipper' => $booking->exportador?->nome,
            'notify' => (string) DB::table('pessoa')->where('pessoa_id', $booking->pessoa_id_notify)->value('nome'),
            'ss_line' => $booking->armador?->nome,
            'ss_line_scac' => $booking->armador?->scac,
            'vessel' => $booking->navio?->nome,
            'vg' => $booking->vg,
            'poo' => $this->port($booking->portoOrigem),
            'poo_code' => $booking->portoOrigem?->uncode,
            'pod' => $this->port($booking->portoDestino),
            'pod_code' => $booking->portoDestino?->uncode,
            'etd' => $booking->saida_prevista,
            'eta' => $booking->chegada_prevista,
            'free_time_detention' => $booking->free_time_detention,
            'route' => $booking->via,
            'incoterm' => $booking->incoterm_id ? DB::table('incoterm')->where('incoterm_id', $booking->incoterm_id)->value('nome') : '',
        ];

        foreach (['mbl' => self::MBL_FILE_TYPE, 'hbl' => self::HBL_FILE_TYPE] as $prefix => $type) {
            foreach ($this->files($booking, $type) as $file) {
                $data['embarque']["{$prefix}_file_url"][] = $this->link('partners.booking-file', $file->uid, $representative);
                $data['embarque']["{$prefix}_file_name"][] = $file->name;
            }
        }

        $data['bl'] = $this->bls($booking)->map(fn (Bl $bl) => $this->bl($bl, $digitsOnlyRnc))->all();

        foreach ($this->notes($booking, NoteType::Debit, $representative) as $i => $note) {
            $data['bl'][$i] = [...($data['bl'][$i] ?? []), ...$this->debitNote($note)];
        }

        foreach ($this->notes($booking, NoteType::Credit, $representative) as $i => $note) {
            $data['bl'][$i] = [...($data['bl'][$i] ?? []), ...$this->creditNote($note)];
        }

        return $data;
    }

    /** Embarque::getPortoOrigem do legado: "SANTOS (BRASIL)". */
    private function port(?Porto $port): string
    {
        return $port ? "{$port->nome} (".$port->pais?->nome.')' : '';
    }

    /** @return Collection<int, object> */
    private function files(Embarque $booking, int $type): Collection
    {
        return EmbEmbarqueFile::query()
            ->join('cmn_files', 'cmn_files.id', '=', 'emb_embarque_files.ref_file')
            ->where('emb_embarque_files.ref_embarque', $booking->getKey())
            ->where('emb_embarque_files.ref_file_type', $type)
            ->orderBy('emb_embarque_files.id')
            ->get(['cmn_files.uid', 'cmn_files.name']);
    }

    /** @return Collection<int, Bl> */
    private function bls(Embarque $booking): Collection
    {
        return Bl::query()->where('embarque_id', $booking->getKey())->whereNotNull('bl')->whereNotNull('status')->where('status', '<>', Bl::OPEN)->orderBy('bl_id')->get();
    }

    /** @return array<string, mixed> */
    private function bl(Bl $bl, bool $digitsOnlyRnc): array
    {
        $containers = DB::table('container as c')
            ->leftJoin('tipo_container as t', 't.tipo_container_id', '=', 'c.tipo_container_id')
            ->where('c.bl_id', $bl->getKey())
            ->orderBy('c.container_id')
            ->get(['c.*', 't.nome as type', 't.iso_code']);

        return [
            'mbl' => $bl->mbl_number,
            'hbl' => $bl->bl,
            'shipper' => $bl->shipper,
            'consignee' => $bl->consignee,
            'num_original' => $bl->num_original,
            'rnc' => $digitsOnlyRnc ? preg_replace('/\D/', '', (string) $bl->rnc) : $bl->rnc,
            'notify' => $bl->notify,
            'desc_pkgs' => $bl->desc_pkgs,
            'special_instructions' => $bl->special_instr,
            'containers' => $containers->map(fn (object $c) => [
                'type' => $c->type,
                'type_iso_code' => $c->iso_code,
                'qty_packages' => $c->qty_pkgs,
                'tara' => $c->tara,
                'number' => $c->numero,
                'seals_n1' => $c->seals_n1,
                'seals_n2' => $c->seals_n2,
                'seals_n3' => $c->seals_n3,
                'gross_weight' => $this->number($c->gross_weight),
                'net_weight' => $this->number($c->net_weight),
                'volume' => $this->number($c->volume),
            ])->all(),
        ];
    }

    /** "1.234,50" (formato brasileiro, como o container guarda) vira "1234.50". */
    private function number(?string $value): string
    {
        return str_replace(',', '.', str_replace('.', '', (string) $value));
    }

    /** @return Collection<int, object> */
    private function notes(Embarque $booking, NoteType $type, int $representative): Collection
    {
        return DB::table("{$type->table()} as n")
            ->leftJoin('cmn_currencies as c', 'c.id', '=', 'n.moeda_id')
            ->leftJoin('cmn_files as f', 'f.id', '=', 'n.ref_file')
            ->where('n.ref_embarque', $booking->getKey())
            ->where('n.status', 1)
            ->where('n.ref_agente', $representative)
            ->orderBy('n.id')
            ->get(['n.*', 'c.symbol as currency', 'f.uid as file_uid'])
            ->map(fn (object $note) => $this->withTotals($note, $type, $representative))
            ->values();
    }

    private function withTotals(object $note, NoteType $type, int $representative): object
    {
        $items = DB::table("{$type->itemsTable()} as i")
            ->join('fin_expenses_values as v', 'v.id', '=', 'i.ref_expense')
            ->leftJoin('fin_expenses as e', 'e.id', '=', 'v.ref_expense')
            ->where("i.{$type->itemColumn()}", $note->id)
            ->get(['v.*', 'e.ref_unity as unity']);

        $note->file_url = fn (string $route) => $note->file_uid ? $this->link($route, $note->file_uid, $representative) : null;
        $note->total_debit = $items->sum(fn (object $v) => $v->buying_rate * $this->notes->factor($v));
        $note->total_credit = $items->sum(fn (object $v) => $v->selling_rate * $this->notes->factor($v));

        return $note;
    }

    /** @return array<string, mixed> */
    private function debitNote(object $note): array
    {
        $commission = DB::table('fin_expenses_values as v')
            ->leftJoin('fin_expenses as e', 'e.id', '=', 'v.ref_expense')
            ->where('v.ref_embarque', $note->ref_embarque)
            ->where('v.ref_expense', self::COMMISSION_EXPENSE)
            ->orderBy('v.id')
            ->first(['v.*', 'e.ref_unity as unity']);

        return [
            'debit_note_number' => $note->name,
            'debit_note_currency' => $note->currency,
            'debit_note_tax_currency' => $note->dolar_rate,
            'debit_note_total_debit' => $note->total_debit,
            'debit_note_total_credit' => $note->total_credit,
            'debit_note_handling_fee' => $note->gross_profit,
            'debit_note_handling' => $note->handling,
            'debit_note_exw_expenses_origin' => $note->exw_expenses,
            'debit_note_due_to_dmf' => $note->due_to_dmf,
            'debit_note_due_to_mc_logistics' => $note->due_to_dmf_agent,
            'debit_note_due_to_cnee_agent' => $note->due_to_cnee_agent,
            'debit_note_due_to_shipper_agent' => $note->due_to_shipper_agent,
            'debit_note_url' => ($note->file_url)('partners.debit-note'),
            'debit_note_comission' => $commission ? $commission->buying_rate * $this->notes->factor($commission) : 0,
            'debit_note_origin_comission' => $note->origin_comission,
            'debit_note_total_due_to_dmf' => $note->due_to_dmf + $note->handling + $note->origin_comission + $note->due_to_shipper_agent + $note->exw_expenses,
        ];
    }

    /** @return array<string, mixed> */
    private function creditNote(object $note): array
    {
        return [
            'credit_note_number' => $note->name,
            'credit_note_currency' => $note->currency,
            'credit_note_tax_currency' => $note->dolar_rate,
            'credit_note_url' => ($note->file_url)('partners.credit-note'),
            'credit_note_total_debit' => $note->total_debit,
            'credit_note_total_credit' => $note->total_credit,
            'credit_note_handling_fee' => $note->gross_profit,
            'credit_note_exw_expenses_origin' => $note->exw_expenses,
            'credit_note_due_to_dmf' => $note->due_to_dmf,
            'credit_note_due_to_mc_logistics' => $note->due_to_dmf_agent,
            'credit_note_due_to_cnee_agent' => $note->due_to_cnee_agent,
            'credit_note_due_to_shipper_agent' => $note->due_to_shipper_agent,
            'credit_note_total_due_to_mc_logistics' => $note->due_to_dmf_agent + $note->due_to_cnee_agent,
        ];
    }

    /** Link assinado, com validade, que só vale para o representante que consultou (o controller confere). */
    private function link(string $route, string $uid, int $representative): string
    {
        return URL::temporarySignedRoute($route, now()->addDays(self::LINK_DAYS), ['uid' => $uid, 'rep' => $representative]);
    }
}
