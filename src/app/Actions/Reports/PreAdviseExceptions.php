<?php

namespace App\Actions\Reports;

use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * reports/embarqueSemPreAviso e baixaExcecao (legado), "Exceções Pré-Alerta (EXPO)": as exportações marítimas não canceladas, com saída
 * confirmada há 5 dias ou mais (desde 30/09/2015), sem pré-aviso enviado, sem BL direto e sem baixa. A baixa grava a justificativa.
 */
class PreAdviseExceptions
{
    public function pending(): Builder
    {
        return Embarque::query()
            ->where('impor_expor', 'e')
            ->where('tipo_embarque', 'm')
            ->where('finalizado', '<>', 'c')
            ->where('house_bl', 'not like', '%BL DIRETO%')
            ->where('saida_efetiva', '<=', today()->subDays(5)->toDateString())
            ->where('saida_efetiva', '>=', '2015-09-30')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('departure_confirmation')->whereColumn('departure_confirmation.ref_embarque', 'embarque.embarque_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('emb_pre_advise')->whereColumn('emb_pre_advise.ref_embarque', 'embarque.embarque_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('excecao_pre_alerta')->whereColumn('excecao_pre_alerta.embarque_id', 'embarque.embarque_id'));
    }

    /** Usuário restrito à importação não trabalha com exportação. */
    public static function canUse(User $user): bool
    {
        return ! $user->onlyOperation() || $user->onlyOperation() === 'e';
    }

    /** baixaExcecao: tira a reserva da lista. Fix: o legado gravava qualquer id enviado; aqui só quem pode e quem ainda está na lista. */
    public function dismiss(int $bookingId, ?string $justification, User $user): void
    {
        self::canUse($user) || throw new DomainException('Seu usuário não pode baixar pendências de exportação.');
        $this->pending()->whereKey($bookingId)->exists() || throw new DomainException('A reserva não está na lista de pendências de pré-alerta.');

        DB::table('excecao_pre_alerta')->insert([
            'embarque_id' => $bookingId,
            'justificativa' => $justification,
            'created_by' => $user->getKey(),
            'created_at' => now()->toDateTimeString(),
        ]);
    }
}
