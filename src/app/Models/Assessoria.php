<?php

namespace App\Models;

use App\Models\Concerns\HasReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Assessoria extends Model
{
    use HasReferences;

    /** Em uso: reserva ou empresa vinculada (não pode excluir). */
    protected array $references = [
        'embarque' => 'assessoria_id',
        'pessoa_assessoria' => 'assessoria_id',
    ];

    protected $table = 'assessoria';

    protected $primaryKey = 'assessoria_id';

    public $timestamps = false;

    protected $guarded = [];

    public function contacts(): HasMany
    {
        return $this->hasMany(AssessoriaContato::class, 'assessoria_id', 'assessoria_id');
    }
}
