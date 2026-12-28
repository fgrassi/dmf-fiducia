<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoContainer;
use App\Models\CotacaoImpoItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpo/duplicar (legado): copia o cabeçalho, as despesas e os equipamentos, com referência, data e autor novos, sem o
 * vendedor excluído, e importa de novo as matrizes de cada equipamento. Os PDFs gerados ficam só na original.
 *
 * A cotação antiga, sem equipamento gravado, leva para a cópia os que a tela mostra (o legado os gravava ao abrir a cotação, de
 * onde se duplica); a original não muda.
 */
class DuplicateQuotation
{
    public function __construct(private CreateQuotation $create, private ImportMatrixValues $import) {}

    public function __invoke(CotacaoImpo $quotation, User $user): CotacaoImpo
    {
        return DB::transaction(function () use ($quotation, $user) {
            $copy = CotacaoImpo::findOrFail($quotation->getKey())->replicate();
            $copy->forceFill([
                'referencia' => $this->create->nextReference($user),
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]);

            if (DB::table('vendedor')->where('vendedor_id', $copy->vendedor_id)->whereNotNull('deleted_at')->exists()) {
                $copy->vendedor_id = null;
            }

            // O banco antigo tem datas zeradas, que o MySQL estrito não aceita de volta. A validade máxima é obrigatória.
            if (($copy->getAttributes()['validade'] ?? null) === '0000-00-00') {
                $copy->validade = null;
            }

            if (($copy->getAttributes()['validade_max'] ?? null) === '0000-00-00') {
                $copy->validade_max = today()->toDateString();
            }

            $copy->save();

            $quotation->items()->orderBy('cotacao_impo_item_id')->get()
                ->each(fn (CotacaoImpoItem $item) => $item->replicate()->fill(['cotacao_impo_id' => $copy->getKey()])->save());

            // Na ordem de inclusão, que é a das colunas do PDF.
            $saved = $quotation->containers()->orderBy('cotacao_impo_container_id')->get();

            foreach ($saved->isNotEmpty() ? $saved : $quotation->equipamentos() as $row) {
                CotacaoImpoContainer::create([
                    'cotacao_impo_id' => $copy->getKey(),
                    ...$row->only(['tipo_container_id', 'quantidade', 'flag_imo']),
                ]);
                ($this->import)($copy, (int) $row->tipo_container_id);
            }

            return $copy;
        });
    }
}
