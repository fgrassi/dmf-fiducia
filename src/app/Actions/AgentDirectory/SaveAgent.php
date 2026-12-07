<?php

namespace App\Actions\AgentDirectory;

use App\Models\Pessoa;
use Illuminate\Support\Facades\DB;

/**
 * agente/saveAgente (legado): grava o cadastro do agente e registra no histórico os dados como ficaram. Campos que o usuário
 * não pode alterar (nome, consignar MBL, CNPJ) não vêm em `$data` e ficam como estão.
 */
class SaveAgent
{
    private const HISTORY_FIELDS = [
        'nome' => 'Nome',
        'razao_social' => 'Razão Social',
        'fone1' => 'Telefone 1',
        'fax' => 'Fax',
        'url' => 'Site',
        'histCompleto' => 'Receber Históricos Completos',
        'endereco' => 'Endereço',
        'consignar_mbl' => 'Consignar MBL para',
        'cnpj' => 'CNPJ - NIF',
    ];

    /** @param  array<string, mixed>  $data  colunas de pessoa */
    public function __invoke(Pessoa $agent, array $data, int $userId): Pessoa
    {
        return DB::transaction(function () use ($agent, $data, $userId) {
            $agent->forceFill([...$data, 'updated_by' => $userId, 'dteMovimentacao' => now()])->save();

            DB::table('historico_pessoa')->insert([
                'pessoa_id' => $agent->getKey(),
                'assunto' => 'Atualização dos dados',
                'historico' => $this->snapshot($agent),
                'created_at' => now(),
                'created_by' => $userId,
            ]);

            return $agent;
        });
    }

    private function snapshot(Pessoa $agent): string
    {
        $values = collect(self::HISTORY_FIELDS)->map(fn (string $label, string $field) => [$label, $field === 'histCompleto' ? $this->yesNo($agent->{$field}) : $agent->{$field}]);
        $values->push(['Network', DB::table('network')->where('network_id', $agent->network_id)->value('nome')]);

        return $values->map(fn (array $item) => '<p>'.e($item[0]).': '.e((string) $item[1]).'</p>')->implode('');
    }

    /** agente::simNao (legado). */
    private function yesNo(mixed $value): string
    {
        return match ((string) $value) {
            's', 'true', '1' => 'Sim',
            'n', 'false', '0' => 'Não',
            default => '',
        };
    }
}
