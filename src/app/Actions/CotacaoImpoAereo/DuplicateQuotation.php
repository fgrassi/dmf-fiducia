<?php

namespace App\Actions\CotacaoImpoAereo;

use App\Models\CotacaoImpoAereo;
use App\Models\CotacaoImpoAereoItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** cotacaoImpoAereo/duplicar (legado): a cotação e as despesas, com nova referência, data e autor, sem o vendedor que saiu. */
class DuplicateQuotation
{
    public function __construct(private SaveQuotation $save) {}

    public function __invoke(CotacaoImpoAereo $quotation, User $user): CotacaoImpoAereo
    {
        return DB::transaction(function () use ($quotation, $user) {
            $sellerLeft = DB::table('vendedor')->where('vendedor_id', $quotation->vendedor_id)->whereNotNull('deleted_at')->exists();

            $copy = $quotation->replicate();
            $copy->forceFill([
                'created_at' => now(),
                'created_by' => $user->getKey(),
                'referencia' => $this->save->reference($user),
                'vendedor_id' => $sellerLeft ? null : $quotation->vendedor_id,
            ])->save();

            $quotation->items()->each(fn (CotacaoImpoAereoItem $item) => $item->replicate()->forceFill(['cotacao_impo_aereo_id' => $copy->getKey()])->save());

            return $copy;
        });
    }
}
