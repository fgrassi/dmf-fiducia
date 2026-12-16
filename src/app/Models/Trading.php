<?php

namespace App\Models;

use App\Models\Concerns\HasReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Trading extends Model
{
    use HasReferences;

    /** Em uso: reserva ou empresa vinculada (não pode excluir). */
    protected array $references = [
        'embarque' => 'trading_id',
        'pessoa_trading' => 'trading_id',
    ];

    protected $table = 'trading';

    protected $primaryKey = 'trading_id';

    public $timestamps = false;

    protected $guarded = [];

    public function contacts(): HasMany
    {
        return $this->hasMany(TradingContato::class, 'trading_id', 'trading_id');
    }

    public function brokers(): HasMany
    {
        return $this->hasMany(TradingDespachante::class, 'trading_id', 'trading_id');
    }
}
