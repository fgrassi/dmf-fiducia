<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo importaValoresArmador (legado): traz para um equipamento da cotação as taxas de origem da matriz do armador no
 * porto de origem. Só o custo vem da matriz: a venda fica como estava e a moeda de venda é a do custo.
 *
 * Sem o filtro de início de vigência e sem escolher uma linha por despesa, como no legado: cada linha vigente vira um item, e a
 * linha que repete despesa, valor e moeda de um item que já existe o atualiza.
 *
 * A matriz do cliente (importaValoresCliente) não é chamada ao criar nem ao incluir um equipamento, só ao trocar o cliente. Nela o
 * item é o da mesma despesa e cobrança no equipamento, e traz custo e venda do cliente. Como no legado, as despesas filtradas são
 * as de importação e das duas operações, e a linha vale até o dia anterior ao fim da vigência.
 */
class ImportMatrixValues
{
    public const CARRIER = 'carrier';

    public const CLIENT = 'client';

    /** Taxa de origem em cotacao_expo_item.local. */
    private const ORIGIN = 1;

    private const BRL = 1;

    /**
     * @param  list<string>  $sources  as matrizes a importar; a do armador é a única que o legado importa fora da troca de cliente
     */
    public function __invoke(CotacaoExpo $quotation, int $equipmentId, array $sources = [self::CARRIER]): void
    {
        if (in_array(self::CARRIER, $sources, true)) {
            $this->carrier($quotation, $equipmentId);
        }

        if (in_array(self::CLIENT, $sources, true)) {
            $this->client($quotation, $equipmentId);
        }
    }

    private function carrier(CotacaoExpo $quotation, int $equipmentId): void
    {
        $rows = DB::table('fin_expenses_matrix as m')
            ->join('cmn_armador_porto as p', 'p.id', '=', 'm.ref_armador_porto')
            ->where('p.ref_armador', $quotation->armador_id)
            ->where('p.ref_porto', $quotation->porto_origem_id)
            ->where('m.type', 'e')
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '>', today()->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipmentId))
            ->orderBy('m.id')
            ->get('m.*');

        foreach ($rows as $row) {
            $item = CotacaoExpoItem::query()
                ->where('cotacao_expo_id', $quotation->getKey())
                ->where('despesa_id', $row->ref_expense)
                ->where('valor_compra', $row->expense_value)
                ->where('moeda_compra_id', $row->ref_currency)
                ->where(fn ($q) => $row->ref_equipamento
                    ? $q->whereNull('tipo_container_id')->orWhere('tipo_container_id', $equipmentId)
                    : $q->whereNull('tipo_container_id'))
                ->orderBy('cotacao_expo_item_id')
                ->first() ?? new CotacaoExpoItem;

            $item->forceFill([
                'cotacao_expo_id' => $quotation->getKey(),
                'moeda_compra_id' => $row->ref_currency,
                'valor_compra' => $row->expense_value,
                'moeda_venda_id' => $row->ref_currency,
                'compra_minimo' => $row->compra_minimo,
                'venda_minimo' => $row->venda_minimo,
                'tipo_container_id' => $row->ref_equipamento,
                'despesa_id' => $row->ref_expense,
                'tipo_cobranca' => $row->billing,
                'local' => self::ORIGIN,
            ])->save();
        }
    }

    private function client(CotacaoExpo $quotation, int $equipmentId): void
    {
        $rows = DB::table('matriz_despesa_pessoa as m')
            ->join('fin_expenses as e', 'e.id', '=', 'm.ref_expense')
            ->where('m.pessoa_id', $quotation->pessoa_id)
            ->where('m.due_from', '<=', today()->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '>', today()->toDateString()))
            ->whereIn('e.operation_type', ['i', 'b'])
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipmentId))
            ->whereIn('m.impor_expor', ['e', 'b'])
            ->where(fn (Builder $q) => $q->whereNull('m.porto_id')->orWhere('m.porto_id', $quotation->porto_origem_id))
            ->orderBy('m.id')
            ->get('m.*');

        foreach ($rows as $row) {
            $item = CotacaoExpoItem::query()
                ->where('cotacao_expo_id', $quotation->getKey())
                ->where('tipo_cobranca', $row->billing)
                ->where('despesa_id', $row->ref_expense)
                ->when($row->ref_equipamento, fn ($q) => $q->where('tipo_container_id', $equipmentId), fn ($q) => $q->whereNull('tipo_container_id'))
                ->orderBy('cotacao_expo_item_id')
                ->first() ?? new CotacaoExpoItem;

            $item->forceFill([
                'cotacao_expo_id' => $quotation->getKey(),
                'moeda_compra_id' => $row->moeda_compra_id ?: self::BRL,
                'valor_compra' => $row->valor_compra,
                'moeda_venda_id' => $row->ref_currency,
                'valor_venda' => $row->expense_value,
                'tipo_container_id' => $row->ref_equipamento,
                'despesa_id' => $row->ref_expense,
                'tipo_cobranca' => $row->billing,
                'local' => self::ORIGIN,
            ])->save();
        }
    }
}
