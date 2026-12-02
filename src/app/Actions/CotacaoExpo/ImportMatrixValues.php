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
 * linha que repete despesa, valor e moeda de um item que já existe o atualiza. O que a cotação importa do cliente
 * (importaValoresCliente) não é chamado ao criar, só ao trocar o cliente.
 */
class ImportMatrixValues
{
    /** Taxa de origem em cotacao_expo_item.local. */
    private const ORIGIN = 1;

    public function __invoke(CotacaoExpo $quotation, int $equipmentId): void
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
}
