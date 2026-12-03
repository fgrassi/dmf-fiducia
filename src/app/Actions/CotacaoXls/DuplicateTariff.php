<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXls;
use App\Models\CotacaoXlsArmadorDespesa;
use App\Models\CotacaoXlsItem;
use App\Models\Pessoa;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoXls/duplicar (legado): o tarifário com nova data e autor, para o mesmo cliente ou outro. Para outro cliente com armadores
 * vinculados, só vão as rotas, as taxas e as observações desses armadores. Das taxas de destino, só vão as do destino de alguma
 * rota do armador e com matriz do armador já iniciada e vigente; depois as matrizes de cada rota são reimportadas e a
 * desconsolidação que faltar leva o valor do tarifário original.
 *
 * Diferença do legado, por correção: na cópia para o mesmo cliente a matriz do cliente também é reimportada (o legado só a lia
 * quando o cliente era trocado).
 */
class DuplicateTariff
{
    public function __construct(private ImportMatrices $import) {}

    public function __invoke(CotacaoXls $original, User $user, ?int $clientId = null): CotacaoXls
    {
        $allowed = $clientId ? Pessoa::find($clientId)?->allowedCarrierIds() ?? collect() : collect();
        $keeps = fn (int $carrierId) => $allowed->isEmpty() || $allowed->contains($carrierId);

        return DB::transaction(function () use ($original, $user, $clientId, $keeps) {
            $copy = $original->replicate()->fill([
                'cliente_id' => $clientId ?: $original->cliente_id,
                'created_by' => $user->getKey(),
                'created_at' => now(),
            ]);
            $copy->save();

            foreach ($original->items()->with('valores')->get() as $route) {
                if ($keeps((int) $route->armador_id)) {
                    $routeCopy = $route->replicate()->fill(['cotacao_xls_id' => $copy->getKey()]);
                    $routeCopy->save();
                    $routeCopy->valores()->createMany($route->valores->map(fn ($value) => $value->replicate()->getAttributes())->all());
                }
            }

            $original->despesas()
                ->orderBy('cotacao_xls_armador_despesa_id')
                ->get()
                ->filter(fn (CotacaoXlsArmadorDespesa $fee) => $keeps((int) $fee->armador_id) && $this->copiesFee($original, $fee))
                ->each(fn (CotacaoXlsArmadorDespesa $fee) => $fee->replicate()->fill(['cotacao_xls_id' => $copy->getKey()])->save());

            DB::table('cotacao_xls_observacao_item')
                ->where('cotacao_xls_id', $original->getKey())
                ->orderBy('cotacao_xls_observacao_item_id')
                ->get()
                ->filter(fn (object $note) => $keeps((int) $note->armador_id))
                ->each(fn (object $note) => DB::table('cotacao_xls_observacao_item')->insert([
                    'cotacao_xls_id' => $copy->getKey(),
                    'armador_id' => $note->armador_id,
                    'observacao' => $note->observacao,
                ]));

            $copy->items()->get()->each(fn (CotacaoXlsItem $route) => ($this->import)($route, (int) $original->getKey()));

            return $copy;
        });
    }

    /** deveCopiarDespesaDuplicada (legado). */
    private function copiesFee(CotacaoXls $original, CotacaoXlsArmadorDespesa $fee): bool
    {
        $onRoute = $original->items()->where('armador_id', $fee->armador_id)->where('porto_destino_id', $fee->porto_id)->exists();

        if (! $onRoute) {
            return false;
        }

        $today = today()->toDateString();

        return DB::table('fin_expenses_matrix as m')
            ->join('cmn_armador_porto as p', 'p.id', '=', 'm.ref_armador_porto')
            ->where('p.ref_armador', $fee->armador_id)
            ->where('p.ref_porto', $fee->porto_id)
            ->where('m.ref_expense', $fee->despesa_id)
            ->whereIn('m.type', ['i', 'b'])
            ->where('m.due_from', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $fee->tipo_container_id))
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '0000-00-00')->orWhere('m.due_to', '>=', $today))
            ->exists();
    }
}
