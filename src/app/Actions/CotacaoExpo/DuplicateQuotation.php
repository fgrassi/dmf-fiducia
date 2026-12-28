<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoContainer;
use App\Models\CotacaoExpoItem;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/duplicar (legado): copia o cabeçalho, as despesas e os equipamentos como estão, sem importar as matrizes de novo, com
 * data e autor novos, status Criada, sem o destino final (que é escolhido de novo) e sem o vendedor excluído.
 *
 * A cotação antiga, sem equipamento gravado, leva para a cópia os que a tela mostra (o legado os gravava ao abrir a cotação, de onde
 * se duplica); a original não muda.
 */
class DuplicateQuotation
{
    /** @param  int  $authorId  quem fica como responsável pela cópia: quem duplica ou o autor da original */
    public function __invoke(CotacaoExpo $quotation, int $authorId): CotacaoExpo
    {
        return DB::transaction(function () use ($quotation, $authorId) {
            $copy = CotacaoExpo::findOrFail($quotation->getKey())->replicate();
            $copy->forceFill([
                'created_at' => now(),
                'created_by' => $authorId,
                'destino_final_id' => null,
                'status' => CotacaoExpo::CREATED,
            ]);

            if (DB::table('vendedor')->where('vendedor_id', $copy->vendedor_id)->whereNotNull('deleted_at')->exists()) {
                $copy->vendedor_id = null;
            }

            // O banco antigo tem datas zeradas, que o MySQL estrito não aceita de volta.
            if (($copy->getAttributes()['effective_date'] ?? null) === '0000-00-00') {
                $copy->effective_date = null;
            }

            $copy->save();

            $quotation->items()->orderBy('cotacao_expo_item_id')->get()
                ->each(fn (CotacaoExpoItem $item) => $item->replicate()->fill(['cotacao_expo_id' => $copy->getKey()])->save());

            $saved = $quotation->containers()->orderBy('cotacao_expo_container_id')->get();

            foreach ($saved->isNotEmpty() ? $saved : $quotation->equipamentos() as $row) {
                CotacaoExpoContainer::create([
                    'cotacao_expo_id' => $copy->getKey(),
                    ...$row->only(['tipo_container_id', 'quantidade']),
                ]);
            }

            return $copy;
        });
    }
}
