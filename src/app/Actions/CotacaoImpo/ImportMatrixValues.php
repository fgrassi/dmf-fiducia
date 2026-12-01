<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Cobranca\Items\ChargeIof;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpo importaValores (legado): traz para um equipamento da cotação as matrizes do armador, do agente, do despachante e do
 * cliente, nesta ordem. A mesma despesa e cobrança no equipamento é um item só, então a matriz que vem depois sobrescreve o que
 * ela traz (a do cliente vence). As diferenças de vigência e de filtro entre as quatro são as do legado.
 */
class ImportMatrixValues
{
    public const CARRIER = 'carrier';

    public const AGENT = 'agent';

    public const BROKER = 'broker';

    public const CLIENT = 'client';

    /** Na ordem em que são aplicadas. */
    public const SOURCES = [self::CARRIER, self::AGENT, self::BROKER, self::CLIENT];

    private const BRL = 1;

    /** Matrizes de pessoa e de despachante: despesas de importação ou das duas operações. */
    private const OPERATIONS = ['i', 'b'];

    /** Regra de despesas isenta de IOF. */
    private const IOF_EXEMPT_RULE = 10;

    /** @param  list<string>  $sources  quais matrizes reimportar; a ordem de aplicação é sempre a de SOURCES */
    public function __invoke(CotacaoImpo $quotation, int $equipmentId, array $sources = self::SOURCES): void
    {
        $imo = (bool) DB::table('cotacao_impo_container')
            ->where('cotacao_impo_id', $quotation->getKey())
            ->where('tipo_container_id', $equipmentId)
            ->orderBy('cotacao_impo_container_id')
            ->value('flag_imo');

        foreach (array_intersect(self::SOURCES, $sources) as $source) {
            match ($source) {
                self::CARRIER => $this->carrier($quotation, $equipmentId, $imo),
                self::AGENT => $this->agent($quotation, $equipmentId),
                self::BROKER => $this->broker($quotation, $equipmentId),
                self::CLIENT => $this->client($quotation, $equipmentId),
            };
        }
    }

    /**
     * Matriz do armador no porto de destino. Não olha o início da vigência: de cada despesa e cobrança vale a linha que começa
     * mais tarde, mesmo que ainda não tenha começado.
     */
    private function carrier(CotacaoImpo $quotation, int $equipmentId, bool $imo): void
    {
        $originCountry = DB::table('porto')->where('porto_id', $quotation->porto_origem_id)->value('ref_pais');

        $rows = DB::table('fin_expenses_matrix as m')
            ->join('cmn_armador_porto as p', 'p.id', '=', 'm.ref_armador_porto')
            ->where('p.ref_armador', $quotation->armador_id)
            ->where('p.ref_porto', $quotation->porto_destino_id)
            ->where('m.type', 'i')
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '>', today()->toDateString()))
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipmentId))
            ->orderByDesc('m.due_from')
            ->orderByDesc('m.id')
            ->get('m.*')
            ->reject(fn (object $row) => $row->pais_origem_id !== null && (int) $row->pais_origem_id !== (int) $originCountry)
            ->unique(fn (object $row) => "{$row->ref_expense}_{$row->billing}");

        foreach ($rows as $row) {
            $this->put($quotation, $equipmentId, $row, [
                'moeda_compra_id' => $row->ref_currency,
                'valor_compra' => $imo && $row->imo_value > 0 ? $row->imo_value : $row->expense_value,
                'compra_minimo' => $row->compra_minimo,
                'venda_minimo' => $row->venda_minimo,
                'due_from' => $row->due_from,
                'fin_expenses_matrix_id' => $row->id,
            ]);
        }
    }

    /** Matriz do agente: só custo, sem olhar porto nem o tipo de reserva da linha. */
    private function agent(CotacaoImpo $quotation, int $equipmentId): void
    {
        if (! $quotation->agente_id) {
            return;
        }

        $rows = $this->current(DB::table('matriz_despesa_pessoa as m'), $equipmentId)
            ->where('m.pessoa_id', $quotation->agente_id)
            ->get('m.*');

        $this->putPurchases($quotation, $equipmentId, $rows);
    }

    /** Matriz do despachante do porto de destino, sem as despesas que a matriz do cliente já cobre sem data final. */
    private function broker(CotacaoImpo $quotation, int $equipmentId): void
    {
        $brokerPort = DB::table('despachante_porto')->where('id_porto', $quotation->porto_destino_id)->orderBy('id')->value('id');

        if (! $brokerPort) {
            return;
        }

        $coveredByClient = DB::table('matriz_despesa_pessoa as m')
            ->join('fin_expenses as e', 'e.id', '=', 'm.ref_expense')
            ->where('m.pessoa_id', $quotation->pessoa_id)
            ->where('m.due_from', '<=', today()->toDateString())
            ->whereNull('m.due_to')
            ->whereIn('e.operation_type', self::OPERATIONS)
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipmentId))
            ->where(fn (Builder $q) => $q->whereNull('m.porto_id')->orWhere('m.porto_id', $quotation->porto_destino_id))
            ->pluck('m.ref_expense');

        $rows = $this->current(DB::table('matriz_despesa_despachante as m'), $equipmentId)
            ->where('m.ref_despachante_porto', $brokerPort)
            ->whereNotIn('m.ref_expense', $coveredByClient)
            ->get('m.*');

        $this->putPurchases($quotation, $equipmentId, $rows);
    }

    /** Matriz do cliente no porto de destino: custo (em reais quando a linha não diz a moeda) e venda. */
    private function client(CotacaoImpo $quotation, int $equipmentId): void
    {
        $rows = $this->current(DB::table('matriz_despesa_pessoa as m'), $equipmentId)
            ->where('m.pessoa_id', $quotation->pessoa_id)
            ->whereIn('m.impor_expor', self::OPERATIONS)
            ->where(fn (Builder $q) => $q->whereNull('m.porto_id')->orWhere('m.porto_id', $quotation->porto_destino_id))
            ->get('m.*');

        foreach ($rows as $row) {
            $this->put($quotation, $equipmentId, $row, [
                'moeda_compra_id' => $row->moeda_compra_id ?: self::BRL,
                'valor_compra' => $row->valor_compra,
                'moeda_venda_id' => $row->ref_currency,
                'valor_venda' => $row->expense_value,
            ]);
        }
    }

    /** Linhas vigentes hoje (o último dia ainda vale), de despesas de importação, do equipamento ou sem equipamento. */
    private function current(Builder $query, int $equipmentId): Builder
    {
        $today = today()->toDateString();

        return $query
            ->join('fin_expenses as e', 'e.id', '=', 'm.ref_expense')
            ->whereIn('e.operation_type', self::OPERATIONS)
            ->where('m.due_from', '<=', $today)
            ->where(fn (Builder $q) => $q->whereNull('m.due_to')->orWhere('m.due_to', '>=', $today))
            ->where(fn (Builder $q) => $q->whereNull('m.ref_equipamento')->orWhere('m.ref_equipamento', $equipmentId))
            ->orderBy('m.id');
    }

    /** @param  Collection<int, object>  $rows */
    private function putPurchases(CotacaoImpo $quotation, int $equipmentId, Collection $rows): void
    {
        foreach ($rows as $row) {
            $this->put($quotation, $equipmentId, $row, [
                'moeda_compra_id' => $row->ref_currency,
                'valor_compra' => $row->expense_value,
            ]);
        }
    }

    /**
     * Grava o item da despesa e cobrança no equipamento, criando se não existe. O IOF só é decidido no item novo, para não desfazer
     * o que foi marcado à mão.
     *
     * @param  object{ref_expense: int, billing: string}  $row
     * @param  array<string, mixed>  $values
     */
    private function put(CotacaoImpo $quotation, int $equipmentId, object $row, array $values): void
    {
        $key = [
            'cotacao_impo_id' => $quotation->getKey(),
            'tipo_container_id' => $equipmentId,
            'tipo_cobranca' => $row->billing,
            'despesa_id' => $row->ref_expense,
        ];

        $item = CotacaoImpoItem::query()->where($key)->orderBy('cotacao_impo_item_id')->first() ?? new CotacaoImpoItem($key);
        $item->forceFill([...$values, 'origem' => '0']);

        if (! $item->exists) {
            $item->iof = $this->hasIof((int) $row->ref_expense, (int) ($item->moeda_venda_id ?: $item->moeda_compra_id));
        }

        $item->save();
    }

    /** iofPadraoImportacao: moeda estrangeira (a de venda, senão a de custo) paga IOF, menos BL Fee e as despesas da regra isenta. */
    public function hasIof(int $expenseId, int $currencyId): bool
    {
        return $currencyId !== 0
            && $currencyId !== self::BRL
            && ! in_array($expenseId, ChargeIof::BL_FEE_EXPENSES, true)
            && ! DB::table('regra_despesa_cobranca_item')->where('despesa_id', $expenseId)->where('regra_despesa_cobranca_id', self::IOF_EXEMPT_RULE)->exists();
    }
}
