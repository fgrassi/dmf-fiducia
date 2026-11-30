<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Equipamento da cotação de importação (cotacao_impo_container, MyISAM: o rollback não desfaz). */
class CotacaoImpoContainer extends Model
{
    protected $table = 'cotacao_impo_container';

    protected $primaryKey = 'cotacao_impo_container_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['flag_imo' => 'boolean'];
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(TipoContainer::class, 'tipo_container_id', 'tipo_container_id');
    }
}
