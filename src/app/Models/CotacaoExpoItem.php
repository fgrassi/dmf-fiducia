<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Despesa da cotação de exportação (cotacao_expo_item). `local` 1 é a taxa de origem e 2 a de destino. */
class CotacaoExpoItem extends Model
{
    protected $table = 'cotacao_expo_item';

    protected $primaryKey = 'cotacao_expo_item_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'all_in' => 'boolean',
            'oculta' => 'boolean',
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

    /**
     * verificaVenda (legado): cobrança PP com venda acima do custo e menos de 10% de margem, na mesma moeda.
     * Sem custo o legado divide por zero e não marca.
     */
    public function hasLowMargin(): bool
    {
        return $this->tipo_cobranca === 'p'
            && (float) $this->valor_compra > 0
            && (float) $this->valor_venda > (float) $this->valor_compra
            && (float) $this->valor_venda / (float) $this->valor_compra < 1.1
            && (int) $this->moeda_compra_id === (int) $this->moeda_venda_id;
    }
}
