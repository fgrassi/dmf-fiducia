<?php

namespace App\Actions\Correio;

use App\Models\ControleCorreio;
use App\Models\FinExpenses;
use App\Models\FinExpensesValues;
use App\Services\LegacyMath;
use Illuminate\Support\Facades\DB;

/**
 * A despesa CORREIO (1082, due to 10) que o lançamento do legado cria em cada reserva do envio, com o valor rateado em partes
 * iguais. A despesa da reserva é a primeira dela (`[0]` do legado). O legado trava qualquer mudança no envio quando uma dessas
 * despesas já entrou numa capa de contabilidade.
 */
class MailingExpense
{
    public const EXPENSE_ID = 1082;

    public const DUE_TO_ID = 10;

    public function of(int $bookingId): ?FinExpensesValues
    {
        return FinExpensesValues::where('ref_embarque', $bookingId)->where('ref_expense', self::EXPENSE_ID)->orderBy('id')->first();
    }

    public function isInCover(ControleCorreio $mailing): bool
    {
        $ids = $mailing->bookings()->pluck('embarque_id')->map(fn ($bookingId) => $this->of($bookingId)?->getKey())->filter();

        return $ids->isNotEmpty() && DB::table('capa_processo_despesa_item')->whereIn('fin_expenses_values_id', $ids)->exists();
    }

    /** Reparte o valor do envio entre as reservas que ele tem agora, nas despesas que elas já têm. */
    public function share(ControleCorreio $mailing): void
    {
        $bookings = $mailing->bookings()->pluck('embarque_id');

        if ($bookings->isEmpty()) {
            return;
        }

        $part = LegacyMath::round((float) $mailing->valor / $bookings->count());

        foreach ($bookings as $bookingId) {
            $this->of($bookingId)?->forceFill(['buying_rate' => $part, 'selling_rate' => null, 'updated_by' => auth()->id(), 'updated_at' => now()->toDateString()])->save();
        }
    }

    public function create(int $bookingId, float $value): void
    {
        FinExpensesValues::forceCreate([
            'ref_expense' => self::EXPENSE_ID,
            'ref_embarque' => $bookingId,
            'buying_rate' => LegacyMath::round($value),
            'selling_rate' => null,
            'ref_currency_br' => FinExpenses::find(self::EXPENSE_ID)?->ref_currency,
            'ref_currency_sr' => null,
            'created_by' => auth()->id(),
            'created_at' => now()->toDateString(),
            'ref_due_to' => self::DUE_TO_ID,
            'all_in' => 1,
        ]);
    }

    public function delete(int $bookingId): void
    {
        $this->of($bookingId)?->delete();
    }
}
