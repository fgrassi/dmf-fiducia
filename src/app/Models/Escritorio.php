<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Escritório de um agente (escritorio no legado): nome, NIF e endereço (`observacoes`). */
class Escritorio extends Model
{
    protected $table = 'escritorio';

    protected $primaryKey = 'escritorio_id';

    public $timestamps = false;

    protected $guarded = [];
}
