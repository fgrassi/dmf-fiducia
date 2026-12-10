<?php

namespace App\Actions\Companies\Notices;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\AgentePais;
use App\Models\ConsultaCnpj;
use App\Models\Pessoa;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Avisos de cadastro do módulo cron do legado: avisoConsultaCnpj (consultas de CNPJ vencidas ou que vencem em 15 dias),
 * avisoUsuariosBloqueados, enviaRelAgentesCadastrados (agentes cadastrados hoje) e relatorioClientesComRestricoes. Mandam e-mail só
 * quando há linha a listar, menos o relatório de clientes com restrição, que o legado envia todo dia (vazio, avisa que não há).
 *
 * Diferenças do legado: a consulta de CNPJ e os usuários bloqueados já não vão com tabela vazia; as restrições totais saem uma por
 * cliente (a última ativa de cada) e não só a última de todas (o legado limitava a lista a uma linha).
 */
class CompanyNotices
{
    private const CNPJ_DAYS = 15;

    private const BLOCKED_AFTER = 3;

    private const AGENT_TYPE = 1;

    /** @return int consultas listadas */
    public function cnpjReviews(): int
    {
        if (! Notice::CnpjReviews->enabled()) {
            return 0;
        }

        $rows = Pessoa::query()
            ->with('currentCnpjReview')
            ->whereIn('pessoa_id', ConsultaCnpj::query()
                ->where('ativo', 1)
                ->where('data_consulta', '<', today()->addDays(self::CNPJ_DAYS)->toDateString())
                ->select('pessoa_id'))
            ->orderBy('nome')
            ->orderBy('pessoa_id')
            ->get()
            ->map(fn (Pessoa $company) => [
                'nome' => $company->nome,
                'cnpj' => $company->cnpj,
                'cadastro' => $company->currentCnpjReview?->created_at?->format('d/m/Y'),
                'validade' => $company->currentCnpjReview?->data_consulta?->format('d/m/Y'),
                'status' => ConsultaCnpj::LABELS[$company->cnpjStatus()] ?? '',
                'obs' => $company->currentCnpjReview?->observacao,
            ]);

        return $this->list(Notice::CnpjReviews, $rows);
    }

    /** @return int usuários listados */
    public function blockedUsers(): int
    {
        if (! Notice::BlockedUsers->enabled()) {
            return 0;
        }

        $rows = User::query()
            ->where('ctr_bloqueio', '>=', self::BLOCKED_AFTER)
            ->where('status', 1)
            ->orderBy('usuario_id')
            ->get()
            ->map(fn (User $user) => [
                'usuario_id' => $user->getKey(),
                'nome' => $user->nome,
                'login' => $user->login,
                'email' => $user->email,
                'ctr_bloqueio' => $user->ctr_bloqueio,
            ]);

        return $this->list(Notice::BlockedUsers, $rows);
    }

    /** @return int agentes listados */
    public function newAgents(): int
    {
        if (! Notice::NewAgents->enabled()) {
            return 0;
        }

        $agents = AgentePais::query()
            ->with(['agent', 'country'])
            ->whereHas('agent', fn (Builder $query) => $query
                ->whereDate('dteCadastro', today()->toDateString())
                ->whereIn('pessoa_id', DB::table('pessoa_tipo_pessoa')->where('tipo_pessoa_id', self::AGENT_TYPE)->select('pessoa_id')))
            ->get()
            ->sortBy(fn (AgentePais $agentCountry) => mb_strtolower($agentCountry->agent->nome))
            ->values();
        $networks = DB::table('network')->pluck('nome', 'network_id');
        $creators = User::query()->whereIn('usuario_id', $agents->pluck('created_by'))->pluck('nome', 'usuario_id');

        $rows = $agents->map(fn (AgentePais $agentCountry) => [
            'nome' => $agentCountry->agent->nome,
            'pais' => $agentCountry->country?->nome,
            'network' => $networks[$agentCountry->agent->network_id] ?? '',
            'cadastrado_por' => $creators[$agentCountry->created_by] ?? '',
        ]);

        return $this->list(Notice::NewAgents, $rows, ['data' => today()->format('d/m/Y')]);
    }

    /** @return int clientes listados nas duas tabelas */
    public function clientRestrictions(): int
    {
        if (! Notice::ClientRestrictions->enabled()) {
            return 0;
        }

        $partial = DB::table('restricao_pessoa as r')
            ->join('pessoa as p', 'p.pessoa_id', '=', 'r.pessoa_id')
            ->leftJoin('usuario as u', 'u.usuario_id', '=', 'r.created_by')
            ->where('r.status', 1)
            ->orderBy('p.nome')
            ->orderByDesc('r.restricao_pessoa_id')
            ->get(['p.nome as cliente', 'r.descricao as texto', 'u.nome as usuario', 'r.created_at']);
        $total = DB::table('blacklist_pessoa as b')
            ->join('pessoa as p', 'p.pessoa_id', '=', 'b.pessoa_id')
            ->leftJoin('usuario as u', 'u.usuario_id', '=', 'b.created_by')
            ->where('p.ctr_blacklist', 1)
            ->where('b.status', 1)
            ->whereIn('b.blacklist_pessoa_id', DB::table('blacklist_pessoa')->where('status', 1)->groupBy('pessoa_id')->selectRaw('max(blacklist_pessoa_id)'))
            ->orderBy('p.nome')
            ->get(['p.nome as cliente', 'b.justificativa as texto', 'u.nome as usuario', 'b.created_at']);

        $html = match (true) {
            $partial->isEmpty() && $total->isEmpty() => 'Nenhum cliente com tratamento especial',
            default => $this->restrictionTable('Segue abaixo a relação de clientes com restrições parciais: ', 'Descrição', $partial)
                .$this->restrictionTable('Segue abaixo a relação de clientes com restrições totais: ', 'Justificativa', $total),
        };

        [$subject, $body] = app(RenderNoticeEmail::class)(Notice::ClientRestrictions, ['lista' => $html]);
        app(SendNoticeMail::class)($subject, $body, Notice::ClientRestrictions->recipients());

        return $partial->count() + $total->count();
    }

    /** @param  Collection<int, object>  $restrictions */
    private function restrictionTable(string $intro, string $textTitle, Collection $restrictions): string
    {
        if ($restrictions->isEmpty()) {
            return '';
        }

        return '<p>'.e($intro).'</p>'.NoticeTable::html(
            ['Cliente', $textTitle, 'Adicionado por', 'Adicionado em'],
            $restrictions->map(fn (object $row) => [
                $row->cliente,
                new HtmlString(nl2br(e((string) $row->texto))),
                $row->usuario,
                date('d/m/Y', strtotime($row->created_at)),
            ]),
        ).'<br/>';
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $values
     * @return int linhas listadas
     */
    private function list(Notice $notice, Collection $rows, array $values = []): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['lista' => NoticeTable::forNotice($notice, $rows), ...$values]);
        app(SendNoticeMail::class)($subject, $html, $notice->recipients());

        return $rows->count();
    }
}
