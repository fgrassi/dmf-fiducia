<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Equipamento da cotação de exportação (cotacao_expo_container). */
class CotacaoExpoContainer extends Model
{
    protected $table = 'cotacao_expo_container';

    protected $primaryKey = 'cotacao_expo_container_id';

    public $timestamps = false;

    protected $guarded = [];

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(TipoContainer::class, 'tipo_container_id', 'tipo_container_id');
    }
}
