<?php

namespace App\Actions\Booking;

use App\Models\FinCharges;
use App\Models\FinChargesLog;
use App\Models\FinExpensesValues;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * liberarEdicaoDespesas / revogarLiberacaoEdicaoDespesas (legado): o Financeiro libera a edição da venda de despesas presas só
 * a uma Instrução de Cobrança em aberto, com justificativa de 15 caracteres ou mais, para o Comercial ajustar o valor. A
 * liberação se encerra sozinha ao salvar a despesa (SaveExpense, SellCost) ou é revogada. Vai para o rastreamento da reserva e
 * para o histórico de cada IC; enquanto houver despesa liberada a IC não é recalculada (RecalculateCharge).
 */
class ReleaseExpenseEdit
{
    public const MIN_JUSTIFICATION = 15;

    public function __construct(private ExpenseLocks $locks, private BookingLog $log) {}

    /** usuarioPodeLiberarEdicaoDespesa: financeiro, gerente ou admin. */
    public static function allowed(?User $user): bool
    {
        return (bool) $user?->hasLegacyCredential(['financial', 'manager']);
    }

    /**
     * @param  list<int|string>  $ids
     * @return string mensagem de sucesso (com o que foi recusado)
     *
     * @throws DomainException nada foi liberado
     */
    public function release(array $ids, string $justification, User $user): string
    {
        $justification = trim($justification);

        $this->ensureCanChange($ids, $user);

        if (mb_strlen($justification) < self::MIN_JUSTIFICATION) {
            throw new DomainException('A justificativa deve ter no mínimo '.self::MIN_JUSTIFICATION.' caracteres.');
        }

        return $this->apply($ids, true, $justification, $user);
    }

    /**
     * @param  list<int|string>  $ids
     *
     * @throws DomainException
     */
    public function revoke(array $ids, User $user): string
    {
        $this->ensureCanChange($ids, $user);

        return $this->apply($ids, false, '', $user);
    }

    /** @param list<int|string> $ids */
    private function ensureCanChange(array $ids, User $user): void
    {
        if (! self::allowed($user)) {
            throw new DomainException('Somente o Financeiro pode liberar ou revogar a edição de despesas.');
        }

        if (array_filter($ids) === []) {
            throw new DomainException('Selecione ao menos uma despesa.');
        }
    }

    /** @param list<int|string> $ids */
    private function apply(array $ids, bool $release, string $justification, User $user): string
    {
        $changed = 0;
        $refused = [];

        foreach (array_unique(array_map('intval', array_filter($ids))) as $id) {
            $expense = FinExpensesValues::find($id);

            if (! $expense) {
                $refused[] = "Despesa #{$id} não encontrada.";

                continue;
            }

            $name = $expense->despesa?->label ?? "Despesa #{$id}";
            $allowed = $release ? $this->locks->of($expense)->canRelease() : (bool) $expense->edicao_liberada;

            if (! $allowed) {
                $refused[] = $release ? "{$name}: não é possível liberar a edição." : "{$name}: a edição não está liberada.";

                continue;
            }

            DB::transaction(function () use ($expense, $release, $justification, $user, $name) {
                $expense->forceFill($release
                    ? ['edicao_liberada' => 1, 'edicao_liberada_justificativa' => $justification, 'edicao_liberada_por' => $user->getKey(), 'edicao_liberada_em' => now()]
                    : ['edicao_liberada' => 0, 'edicao_liberada_justificativa' => null, 'edicao_liberada_por' => null, 'edicao_liberada_em' => null])->save();

                $this->record($expense, $name, $release, $justification, $user);
            });
            $changed++;
        }

        if ($changed === 0) {
            throw new DomainException($refused === [] ? 'Nenhuma despesa foi alterada.' : implode(' ', $refused));
        }

        return trim(($release
            ? "{$changed} despesa(s) liberada(s) para edição. Após o ajuste, recalcule a Instrução de Cobrança."
            : "{$changed} liberação(ões) de edição revogada(s).").' '.implode(' ', $refused));
    }

    private function record(FinExpensesValues $expense, string $name, bool $release, string $justification, User $user): void
    {
        $message = "Edição da despesa {$name} (#{$expense->getKey()}) ".($release ? 'liberada' : 'revogada').' pelo Financeiro.'
            .($justification !== '' ? " Justificativa: {$justification}" : '');

        $this->log->track((int) $expense->ref_embarque, 'Liberação de edição de despesa', $message, $user->getKey(), 'u', $justification);

        $chargeIds = DB::table('fin_charges_items')->where('ref_expense', $expense->getKey())->distinct()->pluck('ref_charge');

        foreach (FinCharges::whereIn('id', $chargeIds)->get() as $charge) {
            FinChargesLog::forceCreate([
                'ref_charge' => $charge->id,
                'acao' => 'alteracao',
                'historico' => $message,
                'status_anterior' => $charge->status->value,
                'status_novo' => $charge->status->value,
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]);
        }
    }
}
