<?php

namespace App\Models;

use App\Models\Concerns\HasReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conta analítica do plano de contas das despesas (plano_conta_despesa); cada categoria de despesa aponta para uma. */
class PlanoContaDespesa extends Model
{
    use HasReferences;

    protected $table = 'plano_conta_despesa';

    public $timestamps = false;

    protected $guarded = [];

    /** @var array<string, string> */
    protected array $references = [
        'categoria_despesa' => 'plano_conta_despesa_id',
    ];

    public function categories(): HasMany
    {
        return $this->hasMany(CategoriaDespesa::class, 'plano_conta_despesa_id');
    }

    /** "código - nome", como o legado mostra a conta. */
    public function label(): string
    {
        return $this->codigo.' - '.$this->nome;
    }
}
