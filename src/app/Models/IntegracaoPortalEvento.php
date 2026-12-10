<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Evento DCSA recebido do Portal Integrador para a reserva (consulta ou webhook); `payload` guarda o JSON original. */
class IntegracaoPortalEvento extends Model
{
    protected $table = 'integracao_portal_evento';

    protected $primaryKey = 'integracao_portal_evento_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['lido' => 'boolean'];
    }
}
