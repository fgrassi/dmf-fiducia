<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Agenda do envio semanal do relatório de reservas a um cliente, como importador ou exportador (enviareserva). O cron
 * enviaReserva (legado) lê o dia da semana (1 = segunda ... 7 = domingo) e só a hora de horario_envio.
 */
class EnviaReserva extends Model
{
    public const CLIENT_TYPES = ['importador' => 'Importador', 'exportador' => 'Exportador'];

    public const WEEKDAYS = [1 => 'segunda-feira', 2 => 'terça-feira', 3 => 'quarta-feira', 4 => 'quinta-feira', 5 => 'sexta-feira', 6 => 'sábado', 7 => 'domingo'];

    protected $table = 'enviareserva';

    protected $primaryKey = 'enviareserva_id';

    public $timestamps = false;

    protected $guarded = [];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'cliente_id', 'pessoa_id');
    }
}
