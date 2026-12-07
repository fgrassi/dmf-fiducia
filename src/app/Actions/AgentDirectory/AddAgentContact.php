<?php

namespace App\Actions\AgentDirectory;

use App\Models\AgenteContato;
use App\Models\Pessoa;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * agente/addContact (legado): com justificativa (e-mail fora do domínio do agente) o contato fica aguardando aprovação e o
 * aprovador recebe uma mensagem; o admin e o diretor já cadastram autorizado.
 *
 * Diferença do legado: o legado gravava o telefone no celular e vice-versa.
 */
class AddAgentContact
{
    /** Destinatário da mensagem de contato a aprovar (hardcoded no legado). */
    private const APPROVER_ID = 2325;

    /** @param  array<string, mixed>  $data  colunas de agente_contato */
    public function __invoke(Pessoa $agent, array $data, User $user): AgenteContato
    {
        $pending = filled($data['justificativa'] ?? null) && ! $user->hasLegacyCredential('director');

        return DB::transaction(function () use ($agent, $data, $user, $pending) {
            $contact = $agent->agentContacts()->create([
                ...$data,
                'autorizado' => $pending ? '0' : '1',
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]);

            if ($pending) {
                $messageId = DB::table('cmn_messages')->insertGetId([
                    'author' => $user->getKey(),
                    'subject' => 'Um novo contato foi cadastro e precisa ser aprovado.',
                    'created_at' => now(),
                    'ref_family' => 1,
                ]);

                DB::table('cmn_messages_recipients')->insert(['ref_message' => $messageId, 'recipient' => self::APPROVER_ID, 'status' => 1]);
            }

            return $contact;
        });
    }
}
