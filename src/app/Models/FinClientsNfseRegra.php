<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Regra de NFS-e do cliente ou do grupo de empresas por operação (fin_clients_nfse_regra, impor_expor i/e): tomador padrão, bloqueio da emissão e NFS por grupo de despesas. */
class FinClientsNfseRegra extends Model
{
    protected $table = 'fin_clients_nfse_regra';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'bloquear_emissao' => 'boolean',
            'separar_nf_grupo_despesas' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'ref_client', 'pessoa_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(GrupoEmpresa::class, 'grupo_empresa_id', 'grupo_empresa_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by', 'usuario_id');
    }

    /** Grupos de despesas (regra_despesa_cobranca) com NFS separada. */
    public function expenseRules(): BelongsToMany
    {
        return $this->belongsToMany(RegraDespesaCobranca::class, 'fin_clients_nfse_regra_despesa', 'ref_nfse_regra', 'regra_despesa_cobranca_id');
    }

    /** Regra do grupo, sem cliente específico. */
    public function isGroupRule(): bool
    {
        return (int) $this->grupo_empresa_id > 0 && (int) $this->ref_client <= 0;
    }

    /**
     * FinClientsNfseRegraTable::findAplicavel: a regra do cliente, ou a do grupo se o cliente não tiver a própria.
     * Cliente em mais de um grupo com regra na operação: vale a regra de grupo alterada por último.
     */
    public static function applicableTo(int $clientId, ?string $operation): ?self
    {
        $operation = strtolower(trim((string) $operation));

        if ($clientId <= 0 || ! in_array($operation, ['i', 'e'], true)) {
            return null;
        }

        return self::query()->where('ref_client', $clientId)->where('impor_expor', $operation)->first()
            ?? self::query()
                ->whereIn('grupo_empresa_id', GrupoEmpresaMembro::query()->where('pessoa_id', $clientId)->select('grupo_empresa_id'))
                ->whereNull('ref_client')
                ->where('impor_expor', $operation)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->first();
    }
}
