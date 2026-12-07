<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Histórico do cadastro da pessoa (historico_pessoa no legado): o assunto e, nas atualizações, os dados gravados em HTML. */
class HistoricoPessoa extends Model
{
    protected $table = 'historico_pessoa';

    protected $primaryKey = 'historico_pessoa_id';

    public $timestamps = false;

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'usuario_id');
    }
}
