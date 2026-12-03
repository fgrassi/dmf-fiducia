<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Despesa da cotação de importação aérea (cotacao_impo_aereo_item). `tipo_despesa` separa o frete, a origem e o destino no PDF,
 * `all_in` lista a despesa nos "Inclusos no Frete" e `perc` cobra um percentual do frete aéreo.
 */
class CotacaoImpoAereoItem extends Model
{
    /** getDespesa (legado). */
    public const TYPES = ['f' => 'FRETE', 'o' => 'ORIGEM', 'd' => 'DESTINO'];

    public const WEIGHT_MEASURE_UNIT = 3;

    protected $table = 'cotacao_impo_aereo_item';

    protected $primaryKey = 'cotacao_impo_aereo_item_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'all_in' => 'boolean',
            'oculta' => 'boolean',
            'iof' => 'boolean',
            'valor_compra' => 'float',
            'valor_venda' => 'float',
            'compra_minimo' => 'float',
            'venda_minimo' => 'float',
            'perc' => 'float',
        ];
    }

    public function isWeightMeasure(): bool
    {
        return (int) $this->expense?->ref_unity === self::WEIGHT_MEASURE_UNIT;
    }

    /** verificaVenda (legado): CC vendido acima do custo, na mesma moeda, com menos de 10% de margem. */
    public function hasLowMargin(): bool
    {
        return $this->tipo_cobranca === 'c'
            && $this->valor_compra > 0
            && $this->valor_venda > $this->valor_compra
            && $this->valor_venda / $this->valor_compra < 1.1
            && (int) $this->moeda_compra_id === (int) $this->moeda_venda_id;
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(CotacaoImpoAereo::class, 'cotacao_impo_aereo_id', 'cotacao_impo_aereo_id');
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
