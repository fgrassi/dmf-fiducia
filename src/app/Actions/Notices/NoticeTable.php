<?php

namespace App\Actions\Notices;

use App\Enums\Alert;
use App\Enums\Notice;
use App\Models\Embarque;
use App\Models\FinDemurrage;
use Illuminate\Support\HtmlString;

/** Tabela HTML das listas dos avisos: as células saem escapadas, a menos que venham como HtmlString. */
class NoticeTable
{
    /**
     * A lista de um aviso com as colunas que a tela Avisos escolheu (ou as padrão de NoticeFields), uma linha por reserva ou container.
     *
     * @param  iterable<Embarque|FinDemurrage|array<string, mixed>>  $models  reservas, containers ou arrays com todos os campos do aviso
     */
    public static function forNotice(Notice|Alert $notice, iterable $models): string
    {
        $columns = NoticeFields::columns($notice);
        $catalog = NoticeFields::catalog($notice);

        return self::html(
            array_column($columns, 'title'),
            collect($models)->map(fn (Embarque|FinDemurrage|array $model) => array_map(fn (array $column) => $catalog[$column['field']][1]($model), $columns)),
            NoticeFields::tableAttributes($notice),
            array_keys(array_filter($columns, fn (array $column) => in_array($column['field'], NoticeFields::rightAligned($notice), true))),
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  iterable<list<scalar|HtmlString|null>>  $rows
     * @param  list<int>  $rightAligned  posição das colunas alinhadas à direita
     */
    public static function html(array $columns, iterable $rows, string $attributes = 'border="1"', array $rightAligned = []): string
    {
        $body = '';

        foreach ($rows as $row) {
            $body .= '<tr>'.collect($row)->values()->map(fn ($cell, int $i) => (in_array($i, $rightAligned, true) ? "<td align='right'>" : '<td>').($cell instanceof HtmlString ? $cell : e((string) $cell)).'</td>')->implode('').'</tr>';
        }

        return '<table'.($attributes === '' ? '' : ' '.$attributes).'><tr>'.collect($columns)->map(fn (string $column) => '<th>'.e($column).'</th>')->implode('').'</tr>'.$body.'</table>';
    }
}
