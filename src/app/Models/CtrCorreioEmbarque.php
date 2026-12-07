<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reserva ligada a um envio pelo Correio (ctr_correio_embarque no legado). */
class CtrCorreioEmbarque extends Model
{
    protected $table = 'ctr_correio_embarque';

    protected $primaryKey = 'ctr_correio_embarque_id';

    public $timestamps = false;

    protected $guarded = [];

    public function mailing(): BelongsTo
    {
        return $this->belongsTo(ControleCorreio::class, 'controle_correio_id', 'controle_correio_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Embarque::class, 'embarque_id', 'embarque_id');
    }
}
