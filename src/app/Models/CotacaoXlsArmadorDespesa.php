<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Taxa de destino de um armador no tarifário, por despesa, porto de destino e equipamento (cotacao_xls_armador_despesa). */
class CotacaoXlsArmadorDespesa extends Model
{
    protected $table = 'cotacao_xls_armador_despesa';

    protected $primaryKey = 'cotacao_xls_armador_despesa_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['valor' => 'float', 'profit' => 'float'];
    }

    public function armador(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'armador_id', 'armador_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(FinExpenses::class, 'despesa_id');
    }

    public function moeda(): BelongsTo
    {
        return $this->belongsTo(CmnCurrency::class, 'moeda_id');
    }
}
