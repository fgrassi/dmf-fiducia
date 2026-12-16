<?php

namespace App\Models;

use App\Models\Concerns\HasReferences;
use Illuminate\Database\Eloquent\Model;

/** Categoria das frases do rastreamento (frase_categoria); cada usuário só vê as categorias liberadas para ele. */
class FraseCategoria extends Model
{
    use HasReferences;

    /** Em uso: frase ou usuário vinculado (não pode excluir). */
    protected array $references = [
        'frase_transborda' => 'categoria_id',
        'usuario_frase_categoria' => 'ref_categoria_frase',
    ];

    protected $table = 'frase_categoria';

    public $timestamps = false;

    protected $guarded = [];
}
