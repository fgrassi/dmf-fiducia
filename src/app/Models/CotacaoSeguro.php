<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cotação de seguro de transporte internacional (cotacao_seguro). A cobertura é o valor do seguro sem as despesas de 10% e a
 * cobertura_despesa, com elas; o custo_seguro é o custo calculado pela calculadora, que a reserva de seguro importa.
 */
class CotacaoSeguro extends Model
{
    /** getTipoTransporteNome (legado): o que não é marítimo é aéreo. */
    public const TRANSPORTS = ['m' => 'Marítimo', 'a' => 'Aéreo'];

    /** getTipoGarantia (legado). */
    public const GUARANTEES = ['a' => 'Cobertura Ampla "A"', 'b' => 'Cobertura Ampla "B"', 'c' => 'Cobertura Ampla "C"'];

    protected $table = 'cotacao_seguro';

    protected $primaryKey = 'cotacao_seguro_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'valor_fob' => 'float',
            'valor_frete' => 'float',
            'despesas' => 'float',
            'cobertura' => 'float',
            'cobertura_despesa' => 'float',
            'franquia' => 'float',
            'custo_seguro' => 'float',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id', 'pessoa_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class, 'vendedor_id', 'vendedor_id');
    }

    public function portoOrigem(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_origem_id', 'porto_id');
    }

    public function portoDestino(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_destino_id', 'porto_id');
    }

    public function moeda(): BelongsTo
    {
        return $this->belongsTo(CmnCurrency::class, 'moeda_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'usuario_id');
    }
}
