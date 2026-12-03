<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Rota de um armador no tarifário (cotacao_xls_item); a chave da tabela é a coluna cotacao_xls_item. */
class CotacaoXlsItem extends Model
{
    protected $table = 'cotacao_xls_item';

    protected $primaryKey = 'cotacao_xls_item';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'validade' => 'date',
            'validade_final' => 'date',
        ];
    }

    /** removeItem (legado): a rota sai com os fretes dela. */
    protected static function booted(): void
    {
        static::deleting(fn (CotacaoXlsItem $item) => $item->valores()->delete());
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(CotacaoXls::class, 'cotacao_xls_id', 'cotacao_xls_id');
    }

    public function valores(): HasMany
    {
        return $this->hasMany(CotacaoXlsItemValor::class, 'cotacao_xls_item_id', 'cotacao_xls_item');
    }

    public function armador(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'armador_id', 'armador_id');
    }

    public function agente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'agente_id', 'pessoa_id');
    }

    public function portoOrigem(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_origem_id', 'porto_id');
    }

    public function portoDestino(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_destino_id', 'porto_id');
    }
}
