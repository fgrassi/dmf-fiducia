<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Tarifário (cotacao_xls): para um cliente, uma rota por armador (cotacao_xls_item) com o frete de cada equipamento
 * (cotacao_xls_item_valor) e as taxas de destino de cada armador por despesa, destino e equipamento (cotacao_xls_armador_despesa).
 * Os equipamentos, destinos e armadores do tarifário são os que aparecem nas rotas, na ordem em que entraram.
 */
class CotacaoXls extends Model
{
    protected $table = 'cotacao_xls';

    protected $primaryKey = 'cotacao_xls_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** getReferencia (legado): T, as iniciais de quem criou (menos as palavras minúsculas), o id com três dígitos e o ano. */
    protected function referencia(): Attribute
    {
        return Attribute::get(function () {
            $initials = collect(explode(' ', (string) $this->autor?->nome))
                ->reject(fn (string $word) => ctype_lower(substr($word, 0, 1)))
                ->map(fn (string $word) => substr($word, 0, 1))
                ->implode('');

            return 'T'.$initials.str_pad((string) $this->getKey(), 3, '0', STR_PAD_LEFT).'-'.$this->created_at?->format('y');
        });
    }

    /** @return Collection<int, int> getEquipamentos (legado) */
    public function equipmentIds(): Collection
    {
        return CotacaoXlsItemValor::query()
            ->whereIn('cotacao_xls_item_id', $this->items()->select('cotacao_xls_item'))
            ->orderBy('cotacao_xls_item_id')
            ->orderBy('cotacao_xls_item_valor_id')
            ->pluck('tipo_container_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /** @return Collection<int, int> getDestinos (legado) */
    public function destinationIds(): Collection
    {
        return $this->items()->whereNotNull('porto_destino_id')->pluck('porto_destino_id')->map(fn ($id) => (int) $id)->unique()->values();
    }

    /** @return Collection<int, int> getArmadores (legado) */
    public function carrierIds(): Collection
    {
        return $this->items()->pluck('armador_id')->map(fn ($id) => (int) $id)->unique()->values();
    }

    public function items(): HasMany
    {
        return $this->hasMany(CotacaoXlsItem::class, 'cotacao_xls_id', 'cotacao_xls_id')->orderBy('cotacao_xls_item');
    }

    public function despesas(): HasMany
    {
        return $this->hasMany(CotacaoXlsArmadorDespesa::class, 'cotacao_xls_id', 'cotacao_xls_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'cliente_id', 'pessoa_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'usuario_id');
    }
}
