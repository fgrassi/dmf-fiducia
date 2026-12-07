<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Follow up do agente (agente_obs no legado). */
class AgenteObs extends Model
{
    protected $table = 'agente_obs';

    protected $primaryKey = 'agente_observacao_id';

    public $timestamps = false;

    protected $guarded = [];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'usuario_id');
    }
}
