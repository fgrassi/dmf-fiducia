<?php

namespace App\Actions\AgentDirectory;

use Illuminate\Support\Facades\DB;

/** agente/combo com "add" (legado): cadastra um agente novo só com o nome (pessoa + tipo 1). */
class CreateAgent
{
    public const AGENT_TYPE = 1;

    public function __invoke(string $name, int $userId): int
    {
        return DB::transaction(function () use ($name, $userId) {
            $id = DB::table('pessoa')->insertGetId(['nome' => $name, 'dteCadastro' => now(), 'created_by' => $userId], 'pessoa_id');
            DB::table('pessoa_tipo_pessoa')->insert(['pessoa_id' => $id, 'tipo_pessoa_id' => self::AGENT_TYPE]);

            return $id;
        });
    }
}
