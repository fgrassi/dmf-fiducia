<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * O banco legado não tem chave estrangeira: antes de excluir, confere as tabelas que apontam para o registro.
 *
 * @property array<string, string|list<string>> $references tabela => coluna(s) que guardam a chave deste modelo
 */
trait HasReferences
{
    /** Uma consulta só para todas as tabelas: as listagens chamam isto em cada linha, para esconder o "Excluir". */
    public function isReferenced(): bool
    {
        $checks = $bindings = [];

        foreach ($this->references as $table => $columns) {
            $query = DB::table($table)->where(function ($query) use ($columns) {
                foreach ((array) $columns as $column) {
                    $query->orWhere($column, $this->getKey());
                }
            });

            $checks[] = "exists ({$query->toSql()})";
            array_push($bindings, ...$query->getBindings());
        }

        return $checks !== [] && (bool) DB::selectOne('select '.implode(' or ', $checks).' as referenced', $bindings)->referenced;
    }
}
