<?php

namespace App\Actions\Menu;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** common/addFavorito e removeFavorito (legado): os atalhos do menu de cada usuário, na tabela menu_favorito (nome, url). */
class MenuFavorites
{
    /** Os atalhos do painel novo. As linhas antigas apontam para telas do legado, que não existem aqui. */
    public function listing(User $user): Collection
    {
        $panel = '/'.Filament::getCurrentOrDefaultPanel()->getPath();

        return DB::table('menu_favorito')
            ->where('usuario_id', $user->getKey())
            ->where(fn ($query) => $query->where('url', $panel)->orWhere('url', 'like', $panel.'/%'))
            ->orderBy('nome')
            ->get(['menu_favorito_id', 'nome', 'url']);
    }

    public function has(User $user, string $url): bool
    {
        return $this->own($user, $url)->exists();
    }

    /** Estrela em quem não é favorito, tira de quem é. O legado repetia o atalho. */
    public function toggle(User $user, string $name, string $url): void
    {
        if ($this->own($user, $url)->delete() === 0) {
            DB::table('menu_favorito')->insert(['usuario_id' => $user->getKey(), 'nome' => $name, 'url' => $url]);
        }
    }

    public function remove(User $user, int $id): void
    {
        DB::table('menu_favorito')->where('usuario_id', $user->getKey())->where('menu_favorito_id', $id)->delete();
    }

    private function own(User $user, string $url)
    {
        return DB::table('menu_favorito')->where('usuario_id', $user->getKey())->where('url', $url);
    }
}
