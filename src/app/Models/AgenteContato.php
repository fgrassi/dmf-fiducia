<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Contato de um agente (agente_contato no legado). `autorizado` 0: e-mail fora do domínio do agente, aguardando aprovação. */
class AgenteContato extends Model
{
    /** AgenteContatoTable::$tipo_nome (legado). */
    public const TYPES = ['t' => 'Tracking', 'i' => 'Shipping Instruction', 'b' => 'Tracking/Shipping Instruction'];

    /** AgenteContatoTable::$tipo_operacao (legado). */
    public const OPERATIONS = ['i' => 'IMPO', 'e' => 'EXPO', 'a' => 'IMPO/EXPO'];

    /** AgenteContatoTable::$modal_nome (legado). */
    public const MODALS = ['m' => 'Marítimo', 'a' => 'Aéreo', 'b' => 'Marítimo/Aéreo'];

    protected $table = 'agente_contato';

    public $timestamps = false;

    protected $guarded = [];

    public function port(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_id', 'porto_id');
    }
}
