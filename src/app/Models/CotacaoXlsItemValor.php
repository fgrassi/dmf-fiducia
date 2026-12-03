<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Frete de um equipamento na rota do tarifário (cotacao_xls_item_valor); o cliente vê o valor mais o profit. */
class CotacaoXlsItemValor extends Model
{
    protected $table = 'cotacao_xls_item_valor';

    protected $primaryKey = 'cotacao_xls_item_valor_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['valor' => 'float', 'profit' => 'float'];
    }

    public function moeda(): BelongsTo
    {
        return $this->belongsTo(CmnCurrency::class, 'moeda_id');
    }
}
