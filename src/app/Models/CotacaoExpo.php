<?php

namespace App\Models;

use App\Actions\Booking\ExportQuotationReferences;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Cotação de exportação marítima (cotacao_expo). */
class CotacaoExpo extends Model
{
    public const CREATED = 0;

    public const ASSOCIATED = 1;

    public const FINISHED = 2;

    /** getStatusFilterChoices (legado). */
    public const STATUSES = [
        self::CREATED => 'Criada',
        self::ASSOCIATED => 'Associada a reserva',
        self::FINISHED => 'Finalizada',
    ];

    /** Tipos de container da carga fracionada (LCL): isLCL do legado. */
    public const LCL_EQUIPMENT = [20, 22];

    protected $table = 'cotacao_expo';

    protected $primaryKey = 'cotacao_expo_id';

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

    protected function effectiveDate(): Attribute
    {
        return Attribute::get(fn (?string $value) => self::legacyDate($value));
    }

    private static function legacyDate(?string $value): ?Carbon
    {
        return filled($value) && ! str_starts_with($value, '0000') ? Carbon::parse($value) : null;
    }

    /** getReferencia (legado): iniciais do autor, código, portos e ano. */
    protected function referencia(): Attribute
    {
        return Attribute::get(fn () => $this->exists
            ? (app(ExportQuotationReferences::class)([$this->getKey()])[$this->getKey()] ?? 'N/D')
            : 'N/D');
    }

    /** getStatusNome (legado): o que não é reconhecido vale "Criada". */
    protected function statusName(): Attribute
    {
        return Attribute::get(fn () => self::STATUSES[(int) $this->status] ?? self::STATUSES[self::CREATED]);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id', 'pessoa_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class, 'vendedor_id', 'vendedor_id');
    }

    public function armador(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'armador_id', 'armador_id');
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class, 'produto_id');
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
        return $this->hasMany(CotacaoExpoContainer::class, 'cotacao_expo_id', 'cotacao_expo_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CotacaoExpoItem::class, 'cotacao_expo_id', 'cotacao_expo_id');
    }

    public function embarques(): HasMany
    {
        return $this->hasMany(Embarque::class, 'cotacao_expo_id', 'cotacao_expo_id');
    }

    /**
     * Equipamentos da cotação, por nome. Cotação antiga não tem linhas em cotacao_expo_container: o legado as grava ao abrir a
     * tela (uma de cada tipo usado nos itens); aqui elas só são montadas em memória.
     *
     * @return Collection<int, CotacaoExpoContainer>
     */
    public function equipamentos(): Collection
    {
        $rows = $this->containers()->with('equipment')->get();

        if ($rows->isEmpty()) {
            $rows = $this->items()->with('equipment')->get()
                ->whereNotNull('tipo_container_id')
                ->unique('tipo_container_id')
                ->map(fn (CotacaoExpoItem $item) => (new CotacaoExpoContainer(['tipo_container_id' => $item->tipo_container_id, 'quantidade' => 1]))
                    ->setRelation('equipment', $item->equipment))
                ->toBase();
        }

        return $rows->toBase()->filter(fn (CotacaoExpoContainer $row) => $row->equipment)->sortBy('equipment.nome')->values();
    }

    public function isLcl(): bool
    {
        return $this->containers()->whereIn('tipo_container_id', self::LCL_EQUIPMENT)->exists();
    }
}
