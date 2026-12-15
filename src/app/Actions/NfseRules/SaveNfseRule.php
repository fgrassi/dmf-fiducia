<?php

namespace App\Actions\NfseRules;

use App\Models\FinClientsNfseRegra;
use Illuminate\Support\Facades\DB;

/**
 * nfseRegraCliente/add (legado): uma regra por cliente ou grupo de empresas e operação (salvar de novo para o mesmo alvo e operação atualiza a existente).
 * A regra de grupo grava grupo_empresa_id e deixa ref_client nulo; a do cliente faz o contrário.
 * Os grupos de despesas só valem com "Separar NFS por Grupo de Despesas".
 */
class SaveNfseRule
{
    /** @param  array{ref_client?:?int, grupo_empresa_id?:?int, impor_expor:string, tomador:string, justificativa:string, bloquear_emissao?:bool, separar_nf_grupo_despesas?:bool, expense_rules?:list<int>}  $data */
    public function __invoke(array $data, int $userId, ?FinClientsNfseRegra $rule = null): FinClientsNfseRegra
    {
        $client = ($data['ref_client'] ?? null) ?: null;
        $group = $client ? null : ($data['grupo_empresa_id'] ?? null);

        $rule ??= FinClientsNfseRegra::query()
            ->where('ref_client', $client)
            ->where('grupo_empresa_id', $group)
            ->where('impor_expor', $data['impor_expor'])
            ->first() ?? new FinClientsNfseRegra;
        $split = (bool) ($data['separar_nf_grupo_despesas'] ?? false);

        return DB::transaction(function () use ($rule, $data, $userId, $split, $client, $group) {
            $rule->forceFill([
                'ref_client' => $client,
                'grupo_empresa_id' => $group,
                'impor_expor' => $data['impor_expor'],
                'tomador' => $data['tomador'],
                'justificativa' => $data['justificativa'],
                'bloquear_emissao' => (bool) ($data['bloquear_emissao'] ?? false),
                'separar_nf_grupo_despesas' => $split,
                'updated_at' => now(),
                'updated_by' => $userId,
            ]);

            if (! $rule->exists) {
                $rule->forceFill(['created_at' => now(), 'created_by' => $userId]);
            }

            $rule->save();
            $rule->expenseRules()->sync($split ? ($data['expense_rules'] ?? []) : []);

            return $rule;
        });
    }
}
