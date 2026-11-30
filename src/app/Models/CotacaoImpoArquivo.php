<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** PDF já gerado da cotação de importação (cotacao_impo_arquivo), em uploads/cotacao_impo do tracking. */
class CotacaoImpoArquivo extends Model
{
    public const DIRECTORY = 'cotacao_impo';

    protected $table = 'cotacao_impo_arquivo';

    protected $primaryKey = 'cotacao_impo_arquivo_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'usuario_id');
    }
}
