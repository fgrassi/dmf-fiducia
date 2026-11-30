<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Cotação de importação marítima (cotacao_impo). As validades em branco do legado são gravadas como 0000-00-00. */
class CotacaoImpo extends Model
{
    protected $table = 'cotacao_impo';

    protected $primaryKey = 'cotacao_impo_id';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
            'mostra_armador' => 'boolean',
            'exibir_cliente' => 'boolean',
        ];
    }

    protected function validade(): Attribute
    {
        return Attribute::get(fn (?string $value) => self::legacyDate($value));
    }

    protected function validadeMax(): Attribute
    {
        return Attribute::get(fn (?string $value) => self::legacyDate($value));
    }

    private static function legacyDate(?string $value): ?Carbon
    {
        return filled($value) && ! str_starts_with($value, '0000') ? Carbon::parse($value) : null;
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id', 'pessoa_id');
    }

    public function agente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'agente_id', 'pessoa_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class, 'vendedor_id', 'vendedor_id');
    }

    public function armador(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'armador_id', 'armador_id');
    }

    public function coloader(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'coloader_id', 'armador_id');
    }

    public function portoOrigem(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_origem_id', 'porto_id');
    }

    public function portoDestino(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_destino_id', 'porto_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'usuario_id');
    }

    public function containers(): HasMany
    {
        return $this->hasMany(CotacaoImpoContainer::class, 'cotacao_impo_id', 'cotacao_impo_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CotacaoImpoItem::class, 'cotacao_impo_id', 'cotacao_impo_id');
    }

    public function arquivos(): HasMany
    {
        return $this->hasMany(CotacaoImpoArquivo::class, 'cotacao_impo_id', 'cotacao_impo_id')->orderBy('created_at')->orderBy('cotacao_impo_arquivo_id');
    }

    public function embarques(): HasMany
    {
        return $this->hasMany(Embarque::class, 'cotacao_impo_id', 'cotacao_impo_id');
    }

    /**
     * Equipamentos da cotação, por nome. Cotação antiga não tem linhas em cotacao_impo_container: o legado as grava ao abrir a
     * tela (uma de cada tipo usado nos itens); aqui elas só são montadas em memória.
     *
     * @return Collection<int, CotacaoImpoContainer>
     */
    public function equipamentos(): Collection
    {
        $rows = $this->containers()->with('equipment')->get();

        if ($rows->isEmpty()) {
            $rows = $this->items()->with('equipment')->get()
                ->whereNotNull('tipo_container_id')
                ->unique('tipo_container_id')
                ->map(fn (CotacaoImpoItem $item) => (new CotacaoImpoContainer(['tipo_container_id' => $item->tipo_container_id, 'quantidade' => 1, 'flag_imo' => 0]))
                    ->setRelation('equipment', $item->equipment))
                ->toBase();
        }

        return $rows->toBase()->sortBy('equipment.nome')->values();
    }
}
