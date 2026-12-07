<?php

namespace App\Actions\Notices;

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
     * @param  iterable<Embarque|FinDemurrage>  $models
     */
    public static function forNotice(Notice $notice, iterable $models): string
    {
        $columns = NoticeFields::columns($notice);
        $catalog = NoticeFields::catalog($notice);

        return self::html(
            array_column($columns, 'title'),
            collect($models)->map(fn (Embarque|FinDemurrage $model) => array_map(fn (array $column) => $catalog[$column['field']][1]($model), $columns)),
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  iterable<list<scalar|HtmlString|null>>  $rows
     */
    public static function html(array $columns, iterable $rows): string
    {
        $body = '';

        foreach ($rows as $row) {
            $body .= '<tr>'.collect($row)->map(fn ($cell) => '<td>'.($cell instanceof HtmlString ? $cell : e((string) $cell)).'</td>')->implode('').'</tr>';
        }

        return '<table border="1"><tr>'.collect($columns)->map(fn (string $column) => '<th>'.e($column).'</th>')->implode('').'</tr>'.$body.'</table>';
    }
}
