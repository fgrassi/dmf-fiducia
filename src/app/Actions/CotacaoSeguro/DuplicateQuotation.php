<?php

namespace App\Actions\CotacaoSeguro;

use App\Models\CotacaoSeguro;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** cotacaoSeguro/duplicar (legado): a mesma cotação, com nova referência, data e autor. */
class DuplicateQuotation
{
    public function __construct(private SaveQuotation $save) {}

    public function __invoke(CotacaoSeguro $quotation, User $user): CotacaoSeguro
    {
        return DB::transaction(function () use ($quotation, $user) {
            $copy = $quotation->replicate();
            $copy->forceFill([
                'created_at' => now(),
                'created_by' => $user->getKey(),
                'referencia' => $this->save->reference($user),
            ])->save();

            return $copy;
        });
    }
}
