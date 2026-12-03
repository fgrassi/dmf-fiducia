<?php

namespace App\Actions\CotacaoXls;

use Illuminate\Support\Facades\DB;

/** cotacao_xls_observacao_item: uma observação por armador no tarifário, que vai para o Excel ao lado das taxas dele. */
class CarrierNotes
{
    public function ensure(int $quotationId, int $carrierId): void
    {
        $key = ['cotacao_xls_id' => $quotationId, 'armador_id' => $carrierId];

        if (! DB::table('cotacao_xls_observacao_item')->where($key)->exists()) {
            DB::table('cotacao_xls_observacao_item')->insert($key);
        }
    }

    public function get(int $quotationId, int $carrierId): ?string
    {
        return DB::table('cotacao_xls_observacao_item')
            ->where(['cotacao_xls_id' => $quotationId, 'armador_id' => $carrierId])
            ->orderBy('cotacao_xls_observacao_item_id')
            ->value('observacao');
    }

    /** editObservacaoCotacao (legado). */
    public function save(int $quotationId, int $carrierId, ?string $text): void
    {
        $this->ensure($quotationId, $carrierId);

        $id = DB::table('cotacao_xls_observacao_item')
            ->where(['cotacao_xls_id' => $quotationId, 'armador_id' => $carrierId])
            ->orderBy('cotacao_xls_observacao_item_id')
            ->value('cotacao_xls_observacao_item_id');

        DB::table('cotacao_xls_observacao_item')->where('cotacao_xls_observacao_item_id', $id)->update(['observacao' => $text]);
    }
}
