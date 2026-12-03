<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXlsArmadorDespesa;
use App\Models\CotacaoXlsItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoXls importaMatrizes e verificaDespesasObrigatorias (legado): para cada equipamento do tarifário, traz para as taxas de
 * destino do armador da rota as matrizes do armador, do agente e do cliente no destino da rota, nesta ordem, atualizando o valor
 * (e a moeda) da taxa que já existe quando o valor muda; a que vem depois vence. Depois garante a desconsolidação (despesa 13) em
 * cada equipamento, sem valor ou, na duplicação, com o valor e a moeda do tarifário original.
 *
 * Sem destino na rota não importa nada (o legado tentava gravar as taxas da matriz do cliente sem porto e parava com erro).
 */
class ImportMatrices
{
    public const DECONSOLIDATION = 13;

    public const USD = 2;

    private const OPERATIONS = ['i', 'b'];

    /** @param  ?int  $onlyEquipment  ao incluir um equipamento, o legado só importa o dele */
    public function __invoke(CotacaoXlsItem $route, ?int $originalQuotationId = null, ?int $onlyEquipment = null): void
    {
        if (! $route->porto_destino_id) {
            return;
        }

        $quotation = $route->quotation;

        foreach ($onlyEquipment ? [$onlyEquipment] : $quotation->equipmentIds() as $equipment) {
            $this->carrier($route, $equipment);
            $this->person($route, $equipment, $route->agente_id, fn (Builder $q) => $q->where('m.porto_id', $route->porto_destino_id));
            $this->person($route, $equipment, $quotation->cliente_id, fn (Builder $q) => $q
                ->whereIn('m.impor_expor', self::OPERATIONS)
                ->where(fn (Builder $port) => $port->whereNull('m.porto_id')->orWhere('m.porto_id', $route->porto_destino_id)));
            $this->deconsolidation($route, $equipment, $originalQuotationId);
        }
    }

    /** Matriz do armador no destino, ainda vigente (sem olhar o início), da origem da rota quando a linha diz o país. */
    private function carrier(CotacaoXlsItem $route, int $equipment): void
    {
        $originCountry = DB::table('porto')->where('porto_id', $route->porto_origem_id)->value('ref_pais');

        DB::table('fin_expenses_matrix as m')
            ->join('cmn_armador_porto as p', 'p.id', '=', 'm.ref_armador_porto')
            ->where('p.ref_armador', $route->armador_id)
            ->where('p.ref_porto', $route->porto_destino_id)
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '>=', today()->toDateString()))
            ->whereIn('m.type', self::OPERATIONS)
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipment))
            ->orderBy('m.id')
            ->get('m.*')
            ->reject(fn (object $row) => $row->pais_origem_id !== null && (int) $row->pais_origem_id !== (int) $originCountry)
            ->each(fn (object $row) => $this->put($route, $equipment, $row));
    }

    /** Matriz do agente ou do cliente vigente hoje, de despesas de importação ou das duas operações. */
    private function person(CotacaoXlsItem $route, int $equipment, ?int $personId, callable $filter): void
    {
        if (! $personId) {
            return;
        }

        $today = today()->toDateString();

        DB::table('matriz_despesa_pessoa as m')
            ->join('fin_expenses as e', 'e.id', '=', 'm.ref_expense')
            ->where('m.pessoa_id', $personId)
            ->where('m.due_from', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '>=', $today))
            ->whereIn('e.operation_type', self::OPERATIONS)
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipment))
            ->tap($filter)
            ->orderBy('m.id')
            ->get('m.*')
            ->each(fn (object $row) => $this->put($route, $equipment, $row));
    }

    /** @param  object{ref_expense: int, ref_currency: ?int, expense_value: ?float}  $row */
    private function put(CotacaoXlsItem $route, int $equipment, object $row): void
    {
        $fee = $this->fee($route, $equipment, (int) $row->ref_expense);

        // Como no legado, a moeda só acompanha quando o valor muda.
        if (! $fee->exists || (float) $fee->valor !== (float) $row->expense_value) {
            $fee->forceFill(['moeda_id' => $row->ref_currency, 'valor' => $row->expense_value])->save();
        }
    }

    private function deconsolidation(CotacaoXlsItem $route, int $equipment, ?int $originalQuotationId): void
    {
        $fee = $this->fee($route, $equipment, self::DECONSOLIDATION);

        if ($fee->exists) {
            return;
        }

        $original = $originalQuotationId ? CotacaoXlsArmadorDespesa::query()
            ->where($this->key($route, $equipment, self::DECONSOLIDATION, $originalQuotationId))
            ->orderBy('cotacao_xls_armador_despesa_id')
            ->first() : null;

        $fee->forceFill(['moeda_id' => $original?->moeda_id ?? self::USD, 'valor' => $original?->valor])->save();
    }

    private function fee(CotacaoXlsItem $route, int $equipment, int $expense): CotacaoXlsArmadorDespesa
    {
        $key = $this->key($route, $equipment, $expense, (int) $route->cotacao_xls_id);

        return CotacaoXlsArmadorDespesa::query()->where($key)->orderBy('cotacao_xls_armador_despesa_id')->first() ?? new CotacaoXlsArmadorDespesa($key);
    }

    /** @return array<string, int> */
    private function key(CotacaoXlsItem $route, int $equipment, int $expense, int $quotationId): array
    {
        return [
            'cotacao_xls_id' => $quotationId,
            'armador_id' => (int) $route->armador_id,
            'porto_id' => (int) $route->porto_destino_id,
            'despesa_id' => $expense,
            'tipo_container_id' => $equipment,
        ];
    }
}
