<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Boleto bancário emitido pela API do Sicredi (não é a fin_payment_boleto, que é a declaração da baixa). */
class FinChargesBoletoSicredi extends Model
{
    protected $table = 'fin_charges_boleto_sicredi';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data_vencimento' => 'date',
            'valor' => 'float',
            'desconto_valor' => 'float',
            'desconto_data' => 'date',
            'valor_liquidacao' => 'float',
            'valor_juros' => 'float',
            'valor_multa' => 'float',
            'valor_desconto' => 'float',
            'data_liquidacao' => 'date',
        ];
    }

    public function charge(): BelongsTo
    {
        return $this->belongsTo(FinCharges::class, 'ref_charge', 'id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(CmnFile::class, 'ref_file', 'id');
    }

    /** temEmitidoPorCobranca: a cobrança já tem boleto emitido, inclusive de parcela. */
    public static function hasIssued(int $chargeId): bool
    {
        return self::issuedQuery($chargeId)->exists();
    }

    /** getEmitidoPorCobranca: o último boleto emitido do valor inteiro (sem parcela), com linha digitável. */
    public static function issuedFor(int $chargeId): ?self
    {
        return self::issuedQuery($chargeId)->whereNull('parcela_indice')->orderByDesc('id')->first();
    }

    /** getEmitidoPorIndice: o boleto emitido da parcela. */
    public static function issuedAt(int $chargeId, int $index): ?self
    {
        return self::issuedQuery($chargeId)->where('parcela_indice', $index)->orderByDesc('id')->first();
    }

    /**
     * listarLiquidadosPorCobranca: os boletos liquidados da cobrança, inclusive parcelas.
     *
     * @return Collection<int, self>
     */
    public static function allSettled(int $chargeId): Collection
    {
        return self::where('ref_charge', $chargeId)->where('status', 'liquidado')->where('linha_digitavel', '<>', '')->orderBy('parcela_indice')->orderBy('id')->get();
    }

    /** temEmitidoOuLiquidadoPorCobranca. */
    public static function hasIssuedOrSettled(int $chargeId): bool
    {
        return self::where('ref_charge', $chargeId)->whereIn('status', ['emitido', 'liquidado'])->where('linha_digitavel', '<>', '')->exists();
    }

    /**
     * listarEmitidosPorCobranca: os boletos emitidos da cobrança, inclusive parcelas.
     *
     * @return Collection<int, self>
     */
    public static function allIssued(int $chargeId): Collection
    {
        return self::issuedQuery($chargeId)->orderBy('parcela_indice')->orderBy('id')->get();
    }

    /**
     * listarPorCobranca: os boletos da cobrança que a tela mostra.
     *
     * @return Collection<int, self>
     */
    public static function listFor(int $chargeId): Collection
    {
        return self::where('ref_charge', $chargeId)
            ->whereIn('status', ['emitido', 'liquidado', 'erro', 'baixado', 'estornado'])
            ->orderBy('parcela_indice')
            ->orderBy('id')
            ->get();
    }

    /** cobrancaTemBoletoParcelado: já há boleto de parcela (emitido, liquidado ou com erro). */
    public static function hasInstallments(int $chargeId): bool
    {
        return self::where('ref_charge', $chargeId)->whereNotNull('parcela_indice')->whereIn('status', ['emitido', 'liquidado', 'erro'])->exists();
    }

    private static function issuedQuery(int $chargeId): Builder
    {
        return self::where('ref_charge', $chargeId)->where('status', 'emitido')->where('linha_digitavel', '<>', '');
    }

    public function isIssued(): bool
    {
        return $this->status === 'emitido' && filled($this->linha_digitavel);
    }

    /** Caminho do PDF no disco tracking_uploads. */
    public function pdfPath(): ?string
    {
        return filled($this->file?->name) ? "boleto/{$this->file->name}.pdf" : null;
    }
}
