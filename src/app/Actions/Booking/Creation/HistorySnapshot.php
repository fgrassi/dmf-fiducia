<?php

namespace App\Actions\Booking\Creation;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** HistEmbarqueTable::registrarSnapshot (legado): a Nutrire lê o MAX(nquando) para saber quando a DMF mudou as datas. */
class HistorySnapshot
{
    /** HistEmbarqueTable::camposRelevantes (legado): só a mudança destes gera foto depois da criação. */
    public const TRACKED = ['saida_prevista', 'chegada_prevista', 'saida_efetiva', 'chegada_efetiva', 'navio_id', 'vg'];

    /** Embarque::preSave (legado): toda escrita que muda data, navio ou VG grava a foto. */
    public function whenChanged(int $bookingId, int $userId, Closure $write): void
    {
        $before = $this->tracked($bookingId);
        $write();

        if ($this->tracked($bookingId) !== $before) {
            $this($bookingId, $userId, 'U');
        }
    }

    public function __invoke(int $bookingId, int $userId, string $operation = 'I'): void
    {
        $booking = (array) DB::table('embarque')->where('embarque_id', $bookingId)->first();
        $row = array_intersect_key($booking, array_flip(Schema::getColumnListing('hist_embarque')));

        DB::table('hist_embarque')->insert([
            ...$row,
            'despachante_id' => $booking['despachante_id'] ?? 0,
            'nsequencia' => (int) DB::table('hist_embarque')->where('embarque_id', $bookingId)->max('nsequencia') + 1,
            'nquando' => now()->toDateTimeString(),
            'noperacao' => $operation,
            'nusuario_id' => $userId,
        ]);
    }

    /** Data vazia e data zerada valem o mesmo. @return list<string> */
    private function tracked(int $bookingId): array
    {
        $booking = (array) DB::table('embarque')->where('embarque_id', $bookingId)->first(self::TRACKED);

        return array_map(fn (mixed $value) => str_starts_with((string) $value, '0000-00-00') ? '' : (string) $value, array_values($booking));
    }
}
