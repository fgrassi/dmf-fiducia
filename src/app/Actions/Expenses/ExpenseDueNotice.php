<?php

namespace App\Actions\Expenses;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/avisoVencimentoDespesa (legado): lembrete ao financeiro dos vencimentos fixos (despesa_vencimento) que caem daqui a
 * 3 dias, com os lançamentos pendentes (despesa status 2) de cada fornecedor/categoria. Dia além do fim do mês vence no
 * último dia (dia 31 em fevereiro vence no 28/29).
 */
class ExpenseDueNotice
{
    private const PENDING = 2;

    /** @return int vencimentos avisados */
    public function __invoke(): int
    {
        if (! Notice::ExpenseDue->enabled()) {
            return 0;
        }

        $target = today()->addDays(3);
        $day = $target->day;
        $lastDay = $target->daysInMonth;
        $due = $target->format('d/m/Y');

        $items = DB::table('despesa_vencimento as v')
            ->join('fornecedor as f', 'f.fornecedor_id', '=', 'v.fornecedor_id')
            ->join('categoria_despesa as c', 'c.categoria_despesa_id', '=', 'v.categoria_despesa_id')
            ->where(fn ($q) => $day === $lastDay ? $q->where('v.dia_vencimento', '>=', $day) : $q->where('v.dia_vencimento', $day))
            ->orderBy('f.nome')
            ->orderBy('c.nome')
            ->orderBy('v.descricao')
            ->get(['v.*', 'f.nome as fornecedor', 'c.nome as categoria']);

        if ($items->isEmpty()) {
            return 0;
        }

        $rows = [];
        $details = '';

        foreach ($items as $v) {
            $rows[] = [
                'fornecedor' => $v->fornecedor,
                'categoria' => $v->categoria,
                'descricao' => filled($v->descricao) ? $v->descricao : '-',
                'dia_vencimento' => new HtmlString(e((string) $v->dia_vencimento).($v->dia_vencimento > $lastDay ? ' <small>(último dia do mês)</small>' : '')),
                'data_vencimento' => $due,
            ];

            $expenses = DB::table('despesa')
                ->where('fornecedor_id', $v->fornecedor_id)
                ->where('categoria_despesa_id', $v->categoria_despesa_id)
                ->where('status', self::PENDING)
                ->orderBy('data_prevista')
                ->get(['valor', 'data_prevista', 'descricao']);

            $details .= '<h4>'.e($v->fornecedor.' / '.$v->categoria.(filled($v->descricao) ? " — {$v->descricao}" : '')).'</h4>';
            $details .= $expenses->isEmpty()
                ? '<p><em>Nenhum lançamento aberto.</em></p>'
                : '<table border="1" cellpadding="4" cellspacing="0" style="margin-bottom: 16px;"><tr><th>Valor</th><th>Data Prevista</th><th>Descrição</th></tr>'
                    .$expenses->map(fn ($d) => '<tr><td align="right">'.number_format((float) $d->valor, 2, ',', '.').'</td>'
                        .'<td align="center">'.(filled($d->data_prevista) ? date('d/m/Y', strtotime($d->data_prevista)) : '-').'</td>'
                        .'<td>'.e($d->descricao).'</td></tr>')->implode('')
                    .'</table>';
        }

        [$subject, $html] = app(RenderNoticeEmail::class)(Notice::ExpenseDue, ['vencimento' => $due, 'lista' => NoticeTable::forNotice(Notice::ExpenseDue, $rows), 'detalhes' => $details]);

        app(SendNoticeMail::class)($subject, $html, Notice::ExpenseDue->recipients());

        return $items->count();
    }
}
