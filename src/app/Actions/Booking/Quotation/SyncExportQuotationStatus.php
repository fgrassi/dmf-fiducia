<?php

namespace App\Actions\Booking\Quotation;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** CotacaoExpo::syncStatusFromEmbarques (legado): com reserva fica "Associada"; sem nenhuma volta a "Criada", a não ser a já finalizada. */
class SyncExportQuotationStatus
{
    private const CREATED = 0;

    private const LINKED = 1;

    private const FINISHED = 2;

    public function __invoke(?int $quotationId): void
    {
        if (! $quotationId) {
            return;
        }

        $hasBookings = DB::table('embarque')->where('cotacao_expo_id', $quotationId)->exists();

        DB::table('cotacao_expo')
            ->where('cotacao_expo_id', $quotationId)
            ->when(! $hasBookings, fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereNull('status')->orWhere('status', '<>', self::FINISHED)))
            ->update(['status' => $hasBookings ? self::LINKED : self::CREATED]);
    }
}
