<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Support\Facades\DB;

/**
 * Paridade com o login do tracking: só entra usuário com status > 0 (exclui aguardando e deletados)
 * e com a aplicação do gerenciador em alguma empresa.
 */
class LegacyUsuarioProvider extends EloquentUserProvider
{
    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?UserContract
    {
        $credentials['__legacy_active'] = function ($query): void {
            $query->activeForLogin()->withManagerApplication();
        };

        return parent::retrieveByCredentials($credentials);
    }

    /**
     * Como no legado (sfGuardValidatorUser): cada senha errada soma em `ctr_bloqueio`, e com 3 o usuário não entra mais.
     * O acerto não zera; quem desbloqueia é o admin, na tela de Usuários.
     *
     * @param  User  $user
     * @param  array<string, mixed>  $credentials
     */
    public function validateCredentials(UserContract $user, #[\SensitiveParameter] array $credentials): bool
    {
        $valid = parent::validateCredentials($user, $credentials);

        if (! $valid) {
            $user->newQuery()->whereKey($user->getKey())->update(['ctr_bloqueio' => DB::raw('coalesce(ctr_bloqueio, 0) + 1')]);
            $user->refresh();
        }

        return $valid;
    }
}
