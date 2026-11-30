<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Booking\Creation\BookingParties;
use App\Models\ConsultaCnpj;
use App\Models\Pessoa;
use Illuminate\Support\Facades\DB;

/** Os avisos que a tela de criação da cotação do legado abre enquanto os campos são escolhidos. Nenhum impede de salvar. */
class QuotationWarnings
{
    /** verificaConsultaCnpj: fora da reserva, consulta expirada ou inexistente não é avisada. */
    private const CNPJ = [ConsultaCnpj::RESTRICTED => 'Restrição', ConsultaCnpj::REVIEW => 'Necessita revisão'];

    public function __construct(private BookingParties $parties) {}

    /** Blacklist, restrições parciais, consulta de CNPJ e a observação de cotação do cadastro. @return list<string> */
    public function client(int $clientId): array
    {
        $client = Pessoa::find($clientId);

        if (! $client) {
            return [];
        }

        $warnings = $this->parties->warnings($clientId, false, false);

        if ($status = self::CNPJ[$client->cnpjStatus()] ?? null) {
            $warnings[] = "Consulta de CNPJ: {$status}";
        }

        if (filled($client->obs_cotacao)) {
            $warnings[] = $this->plain($client->obs_cotacao);
        }

        return $warnings;
    }

    /** vendedorSede (getVendedorPessoaDaSede): o vendedor do cliente no escritório que o atende. */
    public function seller(int $clientId, ?int $sellerId): ?string
    {
        $office = DB::table('pessoa_sede')->where('pessoa_id', $clientId)->orderBy('pessoa_sede_id')->value('sede_id');

        $linked = $office ? DB::table('vendedor_pessoa as vp')
            ->join('vendedor as v', 'v.vendedor_id', '=', 'vp.vendedor_id')
            ->where('vp.pessoa_id', $clientId)
            ->where('v.sede_id', $office)
            ->whereNull('v.deleted_at')
            ->orderBy('vp.vendedor_empresa_id')
            ->first(['v.vendedor_id', 'v.nome']) : null;

        if (! $linked) {
            return 'Cliente não está vinculado a nenhum vendedor';
        }

        return $sellerId && $sellerId !== (int) $linked->vendedor_id ? "Cliente associado a outro vendedor ({$linked->nome})" : null;
    }

    /** Porto::verificaDespachante: o primeiro despachante do porto de destino tem matriz? */
    public function destinationPort(int $portId): ?string
    {
        $brokerPort = DB::table('despachante_porto')->where('id_porto', $portId)->orderBy('id')->value('id');

        return $brokerPort && DB::table('matriz_despesa_despachante')->where('ref_despachante_porto', $brokerPort)->exists()
            ? null
            : 'Não há Despachante/Matriz de Despesa cadastrado para o Porto de Destino';
    }

    public function carrier(int $carrierId): ?string
    {
        $note = $this->plain((string) DB::table('armador')->where('armador_id', $carrierId)->value('obs'));

        return $note === '' ? null : "Observação do Armador: {$note}";
    }

    /** agente/anotacoes: da mais nova para a mais antiga. @return list<string> */
    public function agent(int $agentId): array
    {
        return DB::table('agente_obs as o')
            ->leftJoin('usuario as u', 'u.usuario_id', '=', 'o.created_by')
            ->where('o.pessoa_id', $agentId)
            ->orderByDesc('o.agente_observacao_id')
            ->get(['o.observacao', 'o.created_at', 'u.nome'])
            ->map(fn (object $note) => trim("{$note->nome} ".($note->created_at ? date('d/m/Y', strtotime($note->created_at)) : '')).': '.$this->plain((string) $note->observacao))
            ->all();
    }

    /** Os textos de cadastro vêm de editor rico: as quebras viram linhas e as tags saem. */
    private function plain(string $html): string
    {
        $text = str_ireplace(['</p>', '<br>', '<br/>', '<br />'], "\n", $html);

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
    }
}
