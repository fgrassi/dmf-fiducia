<?php

namespace App\Models;

use App\Enums\OperationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Agente no diretório de um país (agente_pais no legado): ordem, operação, restrição e restrição EXW. */
class AgentePais extends Model
{
    /** Agente que atende importação e exportação; i/e são os do OperationType. */
    public const BOTH = 'a';

    /** Só os agentes dos EUA têm a opção "Usar BL do Agente" (legado). */
    public const USA = 4;

    protected $table = 'agente_pais';

    protected $primaryKey = 'agente_pais_id';

    public $timestamps = false;

    protected $guarded = [];

    /**
     * agente/showAgentePais (legado): o diretor vê todos; financeiro, documentação ou quem tem importação e exportação
     * vê os sem restrição; só importação não vê os de exportação (e vice-versa); sem nenhuma dessas, nenhum.
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->hasLegacyCredential('director')) {
            return;
        }

        $import = $user->hasLegacyCredential('import');
        $export = $user->hasLegacyCredential('export');

        if (! $import && ! $export && ! $user->hasLegacyCredential(['financial', 'docs'])) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('restricao', 0);

        if ($import !== $export && ! $user->hasLegacyCredential(['financial', 'docs'])) {
            $query->where(fn (Builder $query) => $query->where('impor_expor', '<>', ($import ? OperationType::Export : OperationType::Import)->value)->orWhereNull('impor_expor'));
        }
    }

    /** AgentePais::getTipoImporExpor (legado): i/e do OperationType mais o "a". @return array<string, string> */
    public static function operations(): array
    {
        return OperationType::options() + [self::BOTH => 'Importação/Exportação'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'agente_id', 'pessoa_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Pais::class, 'pais_id', 'paises_id');
    }
}
