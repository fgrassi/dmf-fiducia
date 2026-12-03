<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cotação de importação aérea (cotacao_impo_aereo). As despesas ficam em cotacao_impo_aereo_item, por tipo (frete, origem e destino). */
class CotacaoImpoAereo extends Model
{
    /** O despesa_id do frete aéreo, base das despesas cobradas em % do frete (getValorFrete do legado). */
    public const AIR_FREIGHT = 73;

    protected $table = 'cotacao_impo_aereo';

    protected $primaryKey = 'cotacao_impo_aereo_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'validade' => 'date',
            'validade_max' => 'date',
            'peso' => 'float',
            'volume' => 'float',
        ];
    }

    /** getFatorPeso (legado): o maior entre o peso e o peso cubado (volume / 0,006). */
    public static function weightFactor(float $weight, float $volume): float
    {
        return max($weight, $volume / 0.006);
    }

    public function fatorPeso(): float
    {
        return self::weightFactor((float) $this->peso, (float) $this->volume);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CotacaoImpoAereoItem::class, 'cotacao_impo_aereo_id', 'cotacao_impo_aereo_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id', 'pessoa_id');
    }

    public function agente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'agente_id', 'pessoa_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class, 'vendedor_id', 'vendedor_id');
    }

    public function ciaAerea(): BelongsTo
    {
        return $this->belongsTo(CiaAerea::class, 'cia_aerea_id');
    }

    public function portoOrigem(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_origem_id', 'porto_id');
    }

    public function portoDestino(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_destino_id', 'porto_id');
    }
}
