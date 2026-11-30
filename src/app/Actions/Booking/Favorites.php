<?php

namespace App\Actions\Booking;

use App\Models\Embarque;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Os favoritos de cada usuário (embarque_favorito): adicionaFavoritoEmbarque, removeFavoritoEmbarque e a lista do ícone de
 * estrela do legado. Quem favorita recebe o aviso interno das confirmações (NotifyFavorites).
 */
class Favorites
{
    /** Regra fixa do legado: quando um destes dois usuários favorita, a reserva entra também para o outro. Remover é de cada um. */
    private const SHARED = [140 => 136, 136 => 140];

    public function has(Embarque $booking, User $user): bool
    {
        return $this->of($booking->getKey(), $user->getKey());
    }

    public function add(Embarque $booking, User $user): void
    {
        foreach (array_filter([$user->getKey(), self::SHARED[$user->getKey()] ?? null]) as $userId) {
            // O legado repetia o vínculo.
            if (! $this->of($booking->getKey(), $userId)) {
                DB::table('embarque_favorito')->insert(['embarque_id' => $booking->getKey(), 'usuario_id' => $userId]);
            }
        }
    }

    public function remove(Embarque $booking, User $user): void
    {
        DB::table('embarque_favorito')->where('embarque_id', $booking->getKey())->where('usuario_id', $user->getKey())->delete();
    }

    /** A lista da estrela: sem as reservas que o legado já passou para o painel de resultados (flag_resultado). */
    public function listing(User $user): Builder
    {
        return Embarque::query()
            ->whereIn('embarque_id', DB::table('embarque_favorito')->where('usuario_id', $user->getKey())->select('embarque_id'))
            ->where(fn (Builder $query) => $query->whereNull('flag_resultado')->orWhere('flag_resultado', 0));
    }

    private function of(int $bookingId, int $userId): bool
    {
        return DB::table('embarque_favorito')->where('embarque_id', $bookingId)->where('usuario_id', $userId)->exists();
    }
}
