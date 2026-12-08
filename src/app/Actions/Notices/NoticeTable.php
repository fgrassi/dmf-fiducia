<?php

namespace App\Actions\Notices;

use App\Enums\Alert;
use App\Enums\Notice;
use App\Models\Embarque;
use App\Models\FinDemurrage;
use Closure;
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

        if (NoticeFields::isList($notice)) {
            return self::items(collect($models)->map(fn (Embarque|FinDemurrage|array $model) => array_map(fn (array $column) => $catalog[$column['field']][1]($model), $columns)));
        }

        return self::html(
            array_column($columns, 'title'),
            collect($models)->map(fn (Embarque|FinDemurrage|array $model) => array_map(fn (array $column) => $catalog[$column['field']][1]($model), $columns)),
            NoticeFields::tableAttributes($notice),
            array_keys(array_filter($columns, fn (array $column) => in_array($column['field'], NoticeFields::rightAligned($notice), true))),
            array_keys(array_filter($columns, fn (array $column) => in_array($column['field'], NoticeFields::centered($notice), true))),
            fn (string $title) => NoticeFields::headerCell($notice, $title),
            NoticeFields::striped($notice),
        );
    }

    /**
     * Lista `<ul>` com um `<li>` por linha, os campos separados por " - ".
     *
     * @param  iterable<list<scalar|HtmlString|null>>  $rows
     */
    public static function items(iterable $rows): string
    {
        return '<ul>'.collect($rows)->map(fn (array $row) => '<li>'.collect($row)->map(fn ($cell) => $cell instanceof HtmlString ? $cell : e((string) $cell))->implode(' - ').'</li>')->implode('').'</ul>';
    }

    /**
     * @param  list<string>  $columns
     * @param  iterable<list<scalar|HtmlString|null>>  $rows
     * @param  list<int>  $rightAligned  posição das colunas alinhadas à direita
     * @param  list<int>  $centered  posição das colunas centralizadas
     * @param  (Closure(string): string)|null  $header  célula de título (padrão: <th>)
     * @param  bool  $striped  alterna o fundo cinza e branco das linhas
     */
    public static function html(array $columns, iterable $rows, string $attributes = 'border="1"', array $rightAligned = [], array $centered = [], ?Closure $header = null, bool $striped = false): string
    {
        $body = '';
        $line = 0;

        foreach ($rows as $row) {
            $background = $striped ? " style='background-color:".($line++ % 2 === 0 ? '#f6f6f6' : '#ffffff')."'" : '';
            $body .= "<tr{$background}>".collect($row)->values()->map(fn ($cell, int $i) => match (true) {
                in_array($i, $rightAligned, true) => "<td align='right'>",
                in_array($i, $centered, true) => '<td align="center">',
                default => '<td>',
            }.($cell instanceof HtmlString ? $cell : e((string) $cell)).'</td>')->implode('').'</tr>';
        }

        return '<table'.($attributes === '' ? '' : ' '.$attributes).'><tr>'.collect($columns)->map($header ?? fn (string $column) => '<th>'.e($column).'</th>')->implode('').'</tr>'.$body.'</table>';
    }
}
