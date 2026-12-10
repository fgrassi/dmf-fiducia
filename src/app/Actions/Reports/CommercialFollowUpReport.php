<?php

namespace App\Actions\Reports;

use App\Actions\Notices\NoticeTable;
use App\Actions\Notices\RenderNoticeEmail;
use App\Actions\Notices\SendNoticeMail;
use App\Enums\Notice;
use App\Models\CmnClientFup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * cron/enviaRelatorioFupComercialExportacao e enviaRelatorioFupComercialImportacao (legado): os follow ups de clientes feitos pela
 * equipe de exportação ou de importação (usuários que não são vendedores) que ainda não saíram em um relatório. Sai todo dia, e
 * sem registros o e-mail diz "Nenhum registro realizado".
 *
 * Diferença do legado: o follow up só é marcado como relatado depois que o e-mail sai (o legado marcava antes, e uma falha de envio
 * o perdia).
 */
class CommercialFollowUpReport
{
    private const REPORTED = 1;

    /** @return int follow ups listados */
    public function export(): int
    {
        return $this->send(Notice::CommercialFollowUpExport, 'export', ['exportacao@dmflog.com.br', 'DMF EXPORT'], fn (Builder $query) => $query->where('tipo', 'e'));
    }

    /** @return int follow ups listados */
    public function import(): int
    {
        // o legado envia pelo endereço import@ (e não importacao@), mantido como está
        return $this->send(Notice::CommercialFollowUpImport, 'import', ['import@dmflog.com.br', 'DMF IMPORT'], fn (Builder $query) => $query->where('tipo', '<>', 'e'), 'importacao@dmflog.com.br');
    }

    /**
     * @param  array{0: string, 1: string}  $sender
     * @param  callable(Builder<CmnClientFup>): mixed  $scope
     */
    private function send(Notice $notice, string $credential, array $sender, callable $scope, ?string $replyTo = null): int
    {
        if (! $notice->enabled()) {
            return 0;
        }

        $followUps = CmnClientFup::query()
            ->with(['pessoa.cidade', 'usuario'])
            ->where('status', 0)
            ->tap($scope)
            ->whereHas('usuario', fn (Builder $user) => $user
                ->where('credentials', 'like', "%{$credential}%")
                ->whereNotIn('usuario_id', DB::table('cmn_vendedor_usuario')->select('ref_usuario')))
            ->get()
            ->sortBy([fn (CmnClientFup $a, CmnClientFup $b) => strcasecmp((string) $a->usuario?->nome, (string) $b->usuario?->nome), ['created_at', 'asc'], ['id', 'asc']])
            ->values();

        [$subject, $html] = app(RenderNoticeEmail::class)($notice, ['data' => today()->format('d/m/Y'), 'lista' => $this->table($followUps)]);

        $sent = app(SendNoticeMail::class)($subject, $html, $notice->recipients(), from: $sender[0], fromName: $sender[1], replyTo: $replyTo ?? $sender[0]);

        if ($sent && $followUps->isNotEmpty()) {
            CmnClientFup::query()->whereKey($followUps->modelKeys())->update(['status' => self::REPORTED]);
        }

        return $sent ? $followUps->count() : 0;
    }

    /** @param  Collection<int, CmnClientFup>  $followUps */
    private function table(Collection $followUps): HtmlString
    {
        if ($followUps->isEmpty()) {
            return new HtmlString('<table border="1"><tr><td>Nenhum registro realizado</td></tr></table>');
        }

        $rows = $followUps->map(fn (CmnClientFup $followUp) => [
            explode(' ', (string) $followUp->usuario?->nome)[0],
            $followUp->pessoa?->nome,
            CmnClientFup::TYPES[$followUp->tipo] ?? '',
            new HtmlString(nl2br(e((string) $followUp->descr))),
            $followUp->data_ocorrencia->format('d/M/y'),
            filled($followUp->pessoa?->cidade?->nome) ? $followUp->pessoa->cidade->nome : 'N/D',
            CmnClientFup::VOLUMES[$followUp->volume_embarques] ?? 'N/A',
            CmnClientFup::OPENINGS[$followUp->abertura] ?? 'N/A',
        ]);

        return new HtmlString(NoticeTable::html(
            ['Responsável', 'Cliente', 'Tipo de Follow', 'Registro', 'Data', 'Cidade', 'Volume de Embarque', 'Abertura'],
            $rows,
            'border="1"',
            striped: true,
        ));
    }
}
