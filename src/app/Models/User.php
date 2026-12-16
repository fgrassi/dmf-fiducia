<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** Usuários legados da DMF (tabela `usuario`, compartilhada com tracking e CRM). */
class User extends Authenticatable implements FilamentUser, HasName
{
    use Notifiable;

    protected $table = 'usuario';

    protected $primaryKey = 'usuario_id';

    public $timestamps = false;

    protected $hidden = ['senha'];

    protected $casts = ['aniversario' => 'date'];

    public function getAuthIdentifierName(): string
    {
        return 'usuario_id';
    }

    public function getAuthPassword(): string
    {
        return (string) $this->senha;
    }

    public function getAuthPasswordName(): string
    {
        return 'senha';
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return (int) $this->status > 0
            && ! $this->isBlocked()
            && filled($this->login)
            && filled($this->senha);
    }

    /** Três senhas erradas (`ctr_bloqueio`) bloqueiam a entrada. */
    public function isBlocked(): bool
    {
        return (int) $this->ctr_bloqueio >= 3;
    }

    /** Paridade com UsuarioTable::retrieveByLogin (tracking): status > 0. */
    #[Scope]
    protected function activeForLogin(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), '>', 0);
    }

    /** Usuario::verificarAplicacao (legado): alguma empresa do usuário tem a aplicação 1, o gerenciador. */
    #[Scope]
    protected function withManagerApplication(Builder $query): void
    {
        $query->whereExists(fn ($links) => $links->from('pessoa_usuario as pu')
            ->join('pessoa_aplicacao as pa', 'pa.pessoa_id', '=', 'pu.pessoa_id')
            ->whereColumn('pu.usuario_id', $this->qualifyColumn('usuario_id'))
            ->where('pa.aplicacao_id', 1));
    }

    public function getFilamentName(): string
    {
        return (string) ($this->nome ?: $this->login);
    }

    /** @return list<string> */
    public function credentialList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->credentials))));
    }

    public function hasLegacyCredential(string|array $credentials): bool
    {
        $owned = $this->credentialList();

        return in_array('admin', $owned, true)
            || array_intersect((array) $credentials, $owned) !== [];
    }

    /**
     * Operação que o usuário enxerga (legado): só import ou só export vê a sua; as duas, nenhuma ou admin veem tudo.
     *
     * @return 'i'|'e'|null null: todas
     */
    public function onlyOperation(): ?string
    {
        $import = $this->hasLegacyCredential('import');
        $export = $this->hasLegacyCredential('export');

        return match (true) {
            $import === $export => null,
            $export => 'e',
            default => 'i',
        };
    }

    /** Entrada do módulo despesa (legado): diretor, financeiro com gerente, ou o usuário 2972 (da Sâmila). */
    public function canManageCompanyExpenses(): bool
    {
        return $this->hasLegacyCredential('director')
            || ($this->hasLegacyCredential('financial') && $this->hasLegacyCredential('manager'))
            || (int) $this->getKey() === 2972;
    }
}
