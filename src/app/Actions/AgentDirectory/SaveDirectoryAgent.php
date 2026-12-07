<?php

namespace App\Actions\AgentDirectory;

use App\Models\AgentePais;
use Illuminate\Support\Facades\DB;

/**
 * agente/editNome, editOrdem, editImporExpor, editRestricaoExw, editValorRestricao, editBlAgente e editObservacao
 * (legado), num formulário só: o nome e o "Usar BL do Agente" são do cadastro do agente (pessoa), o resto do agente no país.
 */
class SaveDirectoryAgent
{
    /** @param  array{nome: string, ordem: ?int, impor_expor: ?string, restricao_exw: bool, valor_restricao_exw: ?float, usar_bl_agente?: bool, obs: ?string}  $data */
    public function __invoke(AgentePais $row, array $data, int $userId): void
    {
        DB::transaction(function () use ($row, $data, $userId) {
            $row->update([
                'ordem' => $data['ordem'],
                'impor_expor' => $data['impor_expor'],
                'restricao_exw' => $data['restricao_exw'] ? 's' : 'n',
                'valor_restricao_exw' => $data['valor_restricao_exw'],
                'obs' => $data['obs'],
            ]);

            $agent = DB::table('pessoa')->where('pessoa_id', $row->agente_id);

            if ($agent->value('nome') !== $data['nome']) {
                (clone $agent)->update(['nome' => $data['nome'], 'dteMovimentacao' => now(), 'updated_by' => $userId]);
            }

            if (array_key_exists('usar_bl_agente', $data)) {
                $agent->update(['usar_bl_agente' => (int) $data['usar_bl_agente']]);
            }
        });
    }
}
