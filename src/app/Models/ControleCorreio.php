<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Envio pelo Correio (Sedex) de documentos de uma ou mais reservas (controle_correio). */
class ControleCorreio extends Model
{
    /** `formulario`: envio de documento sem reserva (`s`) ou de reservas (`n`). */
    public const FORM_OPTIONS = ['n' => 'Não', 's' => 'Sim'];

    protected $table = 'controle_correio';

    protected $primaryKey = 'controle_correio_id';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['data_envio' => 'date'];

    public function estado(): BelongsTo
    {
        return $this->belongsTo(Estado::class, 'estados_id', 'estados_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(CtrCorreioEmbarque::class, 'controle_correio_id', 'controle_correio_id')->orderBy('ctr_correio_embarque_id');
    }
}
