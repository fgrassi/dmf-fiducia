<?php

namespace App\Actions\Contabilidade;

use App\Models\GrupoEmpresa;
use App\Models\Pessoa;
use Illuminate\Database\Query\Builder;

/**
 * Filtro por empresa (cliente da reserva) e/ou grupo de empresas dos relatórios de contabilidade (ContabilidadeService::filtroCliente
 * do legado). Restringe embarque.cliente_id; sem empresa nem grupo não filtra.
 */
class ClientFilter
{
    /**
     * @param  array{pessoa_id?: mixed, grupo_empresa_id?: mixed}  $input
     * @return array{pessoa_id: int, grupo_empresa_id: int}
     */
    public static function ids(array $input): array
    {
        return [
            'pessoa_id' => max(0, (int) ($input['pessoa_id'] ?? 0)),
            'grupo_empresa_id' => max(0, (int) ($input['grupo_empresa_id'] ?? 0)),
        ];
    }

    /** @param  array<string, mixed>  $input */
    public static function apply(Builder $query, array $input, string $column = 'e.cliente_id'): Builder
    {
        $ids = self::ids($input);

        return $query
            ->when($ids['pessoa_id'], fn (Builder $q, int $id) => $q->where($column, $id))
            ->when($ids['grupo_empresa_id'], fn (Builder $q, int $id) => $q->whereIn($column, fn (Builder $members) => $members->select('pessoa_id')->from('grupo_empresa_membro')->where('grupo_empresa_id', $id)));
    }

    /**
     * Mesmo filtro para SQL cru, começando em AND (ids sempre inteiros).
     *
     * @param  array<string, mixed>  $input
     */
    public static function sql(array $input, string $column = 'e.cliente_id'): string
    {
        $ids = self::ids($input);

        return ($ids['pessoa_id'] ? " AND {$column} = {$ids['pessoa_id']}" : '')
            .($ids['grupo_empresa_id'] ? " AND {$column} IN (SELECT gem.pessoa_id FROM grupo_empresa_membro gem WHERE gem.grupo_empresa_id = {$ids['grupo_empresa_id']})" : '');
    }

    /**
     * "Empresa: X | Grupo: Y", vazio sem filtro.
     *
     * @param  array<string, mixed>  $input
     */
    public static function label(array $input): string
    {
        $ids = self::ids($input);
        $parts = [];

        if ($ids['pessoa_id']) {
            $parts[] = 'Empresa: '.(trim((string) Pessoa::query()->whereKey($ids['pessoa_id'])->value('nome')) ?: $ids['pessoa_id']);
        }

        if ($ids['grupo_empresa_id']) {
            $parts[] = 'Grupo: '.(trim((string) GrupoEmpresa::query()->whereKey($ids['grupo_empresa_id'])->value('nome')) ?: $ids['grupo_empresa_id']);
        }

        return implode(' | ', $parts);
    }
}
