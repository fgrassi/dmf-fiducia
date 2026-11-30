<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Despesa da cotação de importação (cotacao_impo_item). `origem` marca a taxa de origem e `all_in` a inclusa no frete. */
class CotacaoImpoItem extends Model
{
    public const BILLING = ['c' => 'CC', 'p' => 'PP', 'a' => 'PA', 's' => 'SEG'];

    protected $table = 'cotacao_impo_item';

    protected $primaryKey = 'cotacao_impo_item_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'all_in' => 'boolean',
            'oculta' => 'boolean',
            'origem' => 'boolean',
            'iof' => 'boolean',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(FinExpenses::class, 'despesa_id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(TipoContainer::class, 'tipo_container_id', 'tipo_container_id');
    }

    public function purchaseCurrency(): BelongsTo
    {
        return $this->belongsTo(CmnCurrency::class, 'moeda_compra_id');
    }

    public function saleCurrency(): BelongsTo
    {
        return $this->belongsTo(CmnCurrency::class, 'moeda_venda_id');
    }
}
