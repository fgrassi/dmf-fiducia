<?php

namespace App\Actions\Reports;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/controleAlteracoesExpo (legado): despesas das exportações em andamento (chegada prevista daqui para a frente) lançadas ou
 * alteradas depois da confirmação de saída. Sai mesmo sem registros.
 */
class ExportExpenseChangesReport
{
    /** @return int despesas listadas */
    public function __invoke(): int
    {
        if (! Notice::ExportExpenseChanges->enabled()) {
            return 0;
        }

        $rows = DB::table('embarque as e')
            ->join('departure_confirmation as dc', 'dc.ref_embarque', '=', 'e.embarque_id')
            ->join('fin_expenses_values as f', 'f.ref_embarque', '=', 'e.embarque_id')
            ->join('fin_expenses as d', 'd.id', '=', 'f.ref_expense')
            ->join('usuario as u', 'u.usuario_id', '=', 'f.created_by')
            ->leftJoin('usuario as u2', 'u2.usuario_id', '=', 'f.updated_by')
            ->leftJoin('cmn_currencies as mc', 'mc.id', '=', 'f.ref_currency_br')
            ->leftJoin('cmn_currencies as mv', 'mv.id', '=', 'f.ref_currency_sr')
            ->where('e.impor_expor', 'e')
            ->whereNotIn('e.finalizado', ['c', 'p', 'e'])
            ->where(fn ($q) => $q->whereColumn('f.created_at', '>', 'dc.created_at')->orWhereColumn('f.updated_at', '>', 'dc.created_at'))
            ->where('e.chegada_prevista', '>=', now()->toDateTimeString())
            ->orderBy('e.booking')
            ->orderBy('f.id')
            ->get(['e.booking', 'dc.created_at as confirmed_at', 'u.nome as created_by', 'f.created_at', 'u2.nome as updated_by', 'f.updated_at', 'd.name as expense', 'mc.symbol as buying_currency', 'f.buying_rate', 'mv.symbol as selling_currency', 'f.selling_rate']);

        $date = fn (?string $value): string => $value ? Carbon::parse($value)->format('d/m/Y') : '';
        $money = fn ($value): string => number_format((float) $value, 2, ',', '.');

        $table = $rows->isEmpty()
            ? '<p>Nenhum registro encontrado</p>'
            : NoticeTable::html(
                ['Booking', 'Data Confirmação', 'Despesa', 'Moeda BR', 'Taxa Compra', 'Moeda SR', 'Taxa Venda', 'Criado por', 'Data Criação', 'Atualizado por', 'Data Atualização'],
                $rows->map(fn ($row) => [$row->booking, $date($row->confirmed_at), $row->expense, $row->buying_currency, $money($row->buying_rate), $row->selling_currency, $money($row->selling_rate), $row->created_by, $date($row->created_at), $row->updated_by, $date($row->updated_at)]),
                "border='1'",
            );

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ExportExpenseChanges, ['lista' => new HtmlString($table)]);
        app(SendNoticeMail::class)($subject, $html, Notice::ExportExpenseChanges->recipients());

        return $rows->count();
    }
}
