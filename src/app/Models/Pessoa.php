<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Pessoa extends Model
{
    protected $table = 'pessoa';

    protected $primaryKey = 'pessoa_id';

    public $timestamps = false;

    public function cidade(): BelongsTo
    {
        return $this->belongsTo(Cidade::class, 'cidades_id', 'cidades_id');
    }

    /** Contatos da empresa (usuario via pessoa_usuario). */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'pessoa_usuario', 'pessoa_id', 'usuario_id', 'pessoa_id', 'usuario_id');
    }

    /** Países do agente no diretório (agente_pais). */
    public function agentCountries(): HasMany
    {
        return $this->hasMany(AgentePais::class, 'agente_id', 'pessoa_id');
    }

    public function agentContacts(): HasMany
    {
        return $this->hasMany(AgenteContato::class, 'ref_pessoa', 'pessoa_id');
    }

    public function agentNotes(): HasMany
    {
        return $this->hasMany(AgenteObs::class, 'pessoa_id', 'pessoa_id');
    }

    public function offices(): HasMany
    {
        return $this->hasMany(Escritorio::class, 'pessoa_id', 'pessoa_id');
    }

    /** Prazo e boleto negociados. */
    public function boletoTerms(): HasMany
    {
        return $this->hasMany(FinClientsBoleto::class, 'ref_client', 'pessoa_id');
    }

    /** Cliente fora da cobrança automática. */
    public function chargeExceptions(): HasMany
    {
        return $this->hasMany(FinClientsException::class, 'ref_client', 'pessoa_id');
    }

    /** Contatos que sempre recebem cobranças e recibos. */
    public function billingContacts(): HasMany
    {
        return $this->hasMany(FinContatoCobranca::class, 'ref_pessoa', 'pessoa_id');
    }

    /** Desconto dos clientes Fiducia. */
    public function fiduciaDiscounts(): HasMany
    {
        return $this->hasMany(FiduciaDesconto::class, 'pessoa_id', 'pessoa_id');
    }

    /** Taxas negociadas, no lugar das padrão. */
    public function negotiatedRates(): HasMany
    {
        return $this->hasMany(FinCompaniesRates::class, 'ref_pessoa', 'pessoa_id');
    }

    /** Regras de NFS-e do próprio cliente (as de grupo ficam no grupo). */
    public function nfseRules(): HasMany
    {
        return $this->hasMany(FinClientsNfseRegra::class, 'ref_client', 'pessoa_id');
    }

    public function expenseMatrix(): HasMany
    {
        return $this->hasMany(MatrizDespesaPessoa::class, 'pessoa_id', 'pessoa_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(HistoricoPessoa::class, 'pessoa_id', 'pessoa_id');
    }

    /**
     * Armadores a que o cliente está restrito (pessoa_armador). Vazio: qualquer um.
     *
     * @return Collection<int, int>
     */
    public function allowedCarrierIds(): Collection
    {
        return DB::table('pessoa_armador')->where('pessoa_id', $this->getKey())->pluck('armador_id')->map(fn ($id) => (int) $id);
    }

    /** Pessoa::getUltimaConsulta (legado): a consulta ativa mais recente. */
    public function currentCnpjReview(): HasOne
    {
        return $this->hasOne(ConsultaCnpj::class, 'pessoa_id', 'pessoa_id')
            ->ofMany(['consulta_cnpj_id' => 'max'], fn ($query) => $query->where('ativo', 1));
    }

    /** Pessoa::getStatusAtual (legado): o status vale enquanto a data da consulta não passou; depois expira. */
    public function cnpjStatus(): int
    {
        $review = $this->currentCnpjReview;

        if (! $review) {
            return ConsultaCnpj::NONE;
        }

        return $review->data_consulta->gte(today()) ? (int) $review->status : ConsultaCnpj::EXPIRED;
    }
}
