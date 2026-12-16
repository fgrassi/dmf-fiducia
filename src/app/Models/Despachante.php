<?php

namespace App\Models;

use App\Models\Concerns\HasReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Despachante extends Model
{
    use HasReferences;

    /** Em uso: reserva, porto ou empresa/trading vinculada (não pode excluir). */
    protected array $references = [
        'embarque' => ['despachante_id', 'despachante_dmf_id'],
        'porto' => 'despachante_id',
        'pessoa_despachante' => 'despachante_id',
        'trading_despachante' => 'despachante_id',
    ];

    protected $table = 'despachante';

    protected $primaryKey = 'despachante_id';

    public $timestamps = false;

    protected $guarded = [];

    public function contacts(): HasMany
    {
        return $this->hasMany(DespachanteContato::class, 'ref_despachante', 'despachante_id');
    }

    public function ports(): HasMany
    {
        return $this->hasMany(DespachantePorto::class, 'id_despachante', 'despachante_id');
    }
}
