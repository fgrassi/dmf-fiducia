<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Embarque extends Model
{
    /** EmbarqueTable::$finalizado_nomes (legado). */
    public const STATUSES = [
        'n' => 'Aberto',
        'p' => 'Suspenso',
        's' => 'Chegou ao destino',
        'e' => 'Encerrado',
        'c' => 'Cancelado',
        'd' => 'Descartado',
    ];

    /** tipo_embarque: modal da reserva. */
    public const TYPES = [
        'm' => 'Marítimo',
        'a' => 'Aéreo',
        's' => 'Seguro',
        'd' => 'Desembaraço',
        'r' => 'Correio',
        'h' => 'Handling',
    ];

    protected $table = 'embarque';

    protected $primaryKey = 'embarque_id';

    public $timestamps = false;

    /** Só as reservas da operação (import/export) que o usuário logado enxerga: ver User::onlyOperation. */
    public function scopeOfUserOperation(Builder $query): Builder
    {
        return $query->when(auth()->user()?->onlyOperation(), fn (Builder $q, string $operation) => $q->where('impor_expor', $operation));
    }

    /**
     * Reservas da lista de bookings (booking/list do legado) e das contagens: `tipo_embarque <> 's'` (seguro tem lista própria; em
     * SQL o tipo nulo também fica de fora, como no legado) e com cliente. Reserva sem cliente é cadastro incompleto: não entra.
     */
    public function scopeInBookingList(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('tipo_embarque'), '<>', 's')->whereNotNull($this->qualifyColumn('cliente_id'));
    }

    /**
     * Reservas que o legado consegue abrir: sem tipo não há template (showSuccess não existe) e a exportação sem cliente quebra
     * no formulário de destino final (DestinoFinalForm monta `where pessoa_id =`).
     */
    public function scopeOpenableInLegacy(Builder $query): Builder
    {
        return $query->whereNotNull($this->qualifyColumn('tipo_embarque'))
            ->where(fn (Builder $q) => $q->where($this->qualifyColumn('impor_expor'), '<>', 'e')->orWhereNull($this->qualifyColumn('impor_expor'))->orWhereNotNull($this->qualifyColumn('cliente_id')));
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'cliente_id', 'pessoa_id');
    }

    /** Exportador (shipper): no legado fica em pessoa_id_cliente. */
    public function exportador(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id_cliente', 'pessoa_id');
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class, 'vendedor_id', 'vendedor_id');
    }

    /** Agente: pessoa_id_representante no legado. */
    public function agente(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id_representante', 'pessoa_id');
    }

    public function importador(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id_importador', 'pessoa_id');
    }

    /** Notify: pessoa_id_notify no legado. */
    public function notify(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id_notify', 'pessoa_id');
    }

    /** Contatos da reserva por parte (tabelas embarque_contato_*, ligadas a usuario). */
    public function clientContacts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'embarque_contato_cliente', 'embarque_id', 'usuario_id');
    }

    public function importerContacts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'embarque_contato_importador', 'embarque_id', 'usuario_id');
    }

    public function notifyContacts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'embarque_contato_notify', 'embarque_id', 'usuario_id');
    }

    public function shipperContacts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'embarque_contato', 'embarque_id', 'usuario_id');
    }

    public function armador(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'armador_id', 'armador_id');
    }

    /** Coloader: um armador (coloader_id). */
    public function coloader(): BelongsTo
    {
        return $this->belongsTo(Armador::class, 'coloader_id', 'armador_id');
    }

    public function navio(): BelongsTo
    {
        return $this->belongsTo(Navio::class, 'navio_id', 'navio_id');
    }

    public function navioDestino(): BelongsTo
    {
        return $this->belongsTo(Navio::class, 'navio_id_destino', 'navio_id');
    }

    public function portoOrigem(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_origem_id', 'porto_id');
    }

    public function portoDestino(): BelongsTo
    {
        return $this->belongsTo(Porto::class, 'porto_destino_id', 'porto_id');
    }

    public function escritorio(): BelongsTo
    {
        return $this->belongsTo(Escritorio::class, 'escritorio_id', 'escritorio_id');
    }

    /** Despachante da DMF na importação (despachante_dmf_id), que recebe a relação de reservas sem CE Mercante. */
    public function despachanteDmf(): BelongsTo
    {
        return $this->belongsTo(Despachante::class, 'despachante_dmf_id', 'despachante_id');
    }

    /** A reserva marítima a que a reserva de seguro (tipo 's') está vinculada. */
    public function linkedBooking(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reserva_vinculada_id', 'embarque_id');
    }

    public function ciaAerea(): BelongsTo
    {
        return $this->belongsTo(CiaAerea::class, 'ref_cia_aerea', 'id');
    }

    /** Pagador da Freight Invoice. */
    public function pagador(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'pessoa_id_pagador', 'pessoa_id');
    }

    /** Quem criou a reserva (intIdUser no legado). */
    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'intIdUser', 'usuario_id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(FinCharges::class, 'ref_booking', 'embarque_id');
    }

    public function paymentOrders(): HasMany
    {
        return $this->hasMany(FinPaymentOrder::class, 'ref_embarque', 'embarque_id');
    }

    public function controlePa(): HasOne
    {
        return $this->hasOne(ControlePa::class, 'embarque_id', 'embarque_id');
    }

    /** Freight Invoices da DMF geradas para a reserva (arquivos de tipo 24), a mais nova primeiro. */
    public function freightInvoices(): HasMany
    {
        return $this->hasMany(EmbEmbarqueFile::class, 'ref_embarque', 'embarque_id')
            ->where('ref_file_type', EmbEmbarqueFile::DMF_INVOICE)
            ->orderByDesc('id');
    }

    public function bls(): HasMany
    {
        return $this->hasMany(Bl::class, 'embarque_id', 'embarque_id');
    }

    public function containers(): HasManyThrough
    {
        return $this->hasManyThrough(Container::class, Bl::class, 'embarque_id', 'bl_id', 'embarque_id', 'bl_id');
    }

    /** Todos os arquivos anexados; a aba Documentos de Embarque filtra o que mostra. */
    public function shipmentFiles(): HasMany
    {
        return $this->hasMany(EmbEmbarqueFile::class, 'ref_embarque', 'embarque_id');
    }

    /**
     * Embarque::getIncotermEmb (legado): o nome do incoterm_id. A coluna incoterm_emb, de mesmo nome do método, não é mais
     * preenchida.
     */
    public function incotermName(): string
    {
        return $this->incoterm_id ? (string) DB::table('incoterm')->where('incoterm_id', $this->incoterm_id)->value('nome') : '';
    }

    /** A instrução especial que o legado mostra na reserva: a primeira lançada (instrucao_especial_embarque). */
    public function specialInstruction(): ?object
    {
        return DB::table('instrucao_especial_embarque')->where('embarque_id', $this->getKey())->orderBy('instrucao_especial_embarque_id')->first();
    }

    /** As caixas de arquivo em que o processo está guardado, "número - nome". @return list<string> */
    public function archiveBoxes(): array
    {
        return DB::table('controle_caixa_embarque as e')
            ->join('controle_caixa as c', 'c.controle_caixa_id', '=', 'e.controle_caixa_id')
            ->where('e.embarque_id', $this->getKey())
            ->orderBy('c.controle_caixa_id')
            ->get(['c.controle_caixa_id as id', 'c.nome_caixa'])
            ->map(fn (object $box) => "{$box->id} - {$box->nome_caixa}")
            ->unique()
            ->values()
            ->all();
    }

    /** Embarque::getCargaImo (legado): alguma mercadoria é química. Não é coluna da reserva. */
    public function hasChemicalGoods(): bool
    {
        return DB::table('mercadoria')->where('embarque_id', $this->getKey())->where('quimico', 1)->exists();
    }

    /** Embarque::getCargaPerigosa (legado): alguma mercadoria é carga perigosa. */
    public function hasDangerousGoods(): bool
    {
        return DB::table('mercadoria')->where('embarque_id', $this->getKey())->where('carga_perigosa', 1)->exists();
    }

    /** Embarque::getListaEmbarque (legado): o texto do prazo de IMO e, sem ele, a data dead_line_imo. */
    public function imoDeadlineText(): string
    {
        if (filled($this->lista_embarque)) {
            return (string) $this->lista_embarque;
        }

        return filled($this->dead_line_imo) && ! str_starts_with($this->dead_line_imo, '0000')
            ? Carbon::parse($this->dead_line_imo)->format('d/m/Y H:i:s')
            : '';
    }

    /** Arquivos da instrução de embarque ao agente (ctr_instr = 1). */
    public function instructionFiles(): HasMany
    {
        return $this->hasMany(EmbEmbarqueFile::class, 'ref_embarque', 'embarque_id')->where('ctr_instr', 1)->orderBy('id');
    }

    public function goods(): HasMany
    {
        return $this->hasMany(Mercadoria::class, 'embarque_id', 'embarque_id')->orderBy('nome');
    }

    public function departureConfirmations(): HasMany
    {
        return $this->hasMany(DepartureConfirmation::class, 'ref_embarque', 'embarque_id');
    }

    public function arrivalConfirmations(): HasMany
    {
        return $this->hasMany(ArrivalConfirmation::class, 'ref_embarque', 'embarque_id');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(ComissaoEmbarque::class, 'embarque_id', 'embarque_id');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(FinExpensesValues::class, 'ref_embarque', 'embarque_id');
    }

    public function debitNotes(): HasMany
    {
        return $this->hasMany(FinDebitNotes::class, 'ref_embarque', 'embarque_id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(FinCreditNotes::class, 'ref_embarque', 'embarque_id');
    }

    public function demurrages(): HasMany
    {
        return $this->hasMany(FinDemurrage::class, 'ref_embarque', 'embarque_id')->orderBy('id');
    }

    public function detentions(): HasMany
    {
        return $this->hasMany(FinDetention::class, 'ref_embarque', 'embarque_id')->orderBy('id');
    }

    /** Observações/lembretes da reserva, a mais nova primeiro. */
    public function remarks(): HasMany
    {
        return $this->hasMany(ObservacaoEmbarque::class, 'embarque_id', 'embarque_id')->orderByDesc('created_at');
    }

    /** Mensagens de rastreamento da reserva, a mais recente primeiro. */
    public function trackings(): HasMany
    {
        return $this->hasMany(Transborda::class, 'embarque_id', 'embarque_id')->orderByDesc('data_reg')->orderByDesc('transborda_id');
    }

    /** Mensagens de confirmação de saída (frases da categoria 10). */
    public function departureTrackings(): HasMany
    {
        return $this->trackings()->whereHas('phrase', fn ($query) => $query->where('categoria_id', 10));
    }

    /** Mensagens de confirmação de chegada (frases da categoria 11). */
    public function arrivalTrackings(): HasMany
    {
        return $this->trackings()->whereHas('phrase', fn ($query) => $query->where('categoria_id', 11));
    }

    /** Alterações de rota do navio, a mais recente primeiro. */
    public function routes(): HasMany
    {
        return $this->hasMany(EmbarqueRota::class, 'embarque_id', 'embarque_id')->orderByDesc('rota_id');
    }

    public function amsAfrica(): HasMany
    {
        return $this->hasMany(AmsAfrica::class, 'embarque_id', 'embarque_id');
    }

    public function amsUae(): HasMany
    {
        return $this->hasMany(AmsUae::class, 'embarque_id', 'embarque_id');
    }

    /** Envio dos documentos à origem: um registro por reserva. */
    public function originReleases(): HasMany
    {
        return $this->hasMany(LiberacaoEmbarqueOrigem::class, 'embarque_id', 'embarque_id');
    }

    /** Dados do seguro da reserva de seguro (tipo 's'). */
    public function insuranceConfirmation(): HasOne
    {
        return $this->hasOne(InsuranceConfirmation::class, 'ref_embarque', 'embarque_id')->orderBy('id');
    }

    /** Controle do IMO (importação): um registro por reserva. */
    public function imos(): HasMany
    {
        return $this->hasMany(ControleImoCi::class, 'embarque_id', 'embarque_id');
    }

    /** Envios pelo Correio que levam documentos desta reserva, o mais recente primeiro. */
    public function mailings(): BelongsToMany
    {
        return $this->belongsToMany(ControleCorreio::class, 'ctr_correio_embarque', 'embarque_id', 'controle_correio_id')->orderByDesc('data_envio');
    }

    /** Rastreabilidade (log) da reserva, a mais recente primeiro. */
    public function logs(): HasMany
    {
        return $this->hasMany(Rastreamento::class, 'ref_embarque', 'embarque_id')->orderByDesc('id');
    }

    /** Há pendência de liberação do embarque (`liberacao_embarque` com status 0)? */
    public function hasPendingRelease(): bool
    {
        return DB::table('liberacao_embarque')->where('embarque_id', $this->getKey())->where('status', 0)->exists();
    }

    /** Embarque::getRefArmadorParaPagamentoId (legado): o coloader, se informado, senão o armador da reserva. */
    public function paymentCarrierId(): ?int
    {
        return (int) $this->coloader_id > 0 ? (int) $this->coloader_id : ($this->armador_id ? (int) $this->armador_id : null);
    }

    /** Embarque::getFatorLclImpo (legado): o maior entre peso e volume da cotação (aéreo: volume ÷ 0,006). */
    public function importFactor(): ?float
    {
        $weight = (float) $this->peso_cotacao;
        $volume = (float) $this->volume_cotacao;

        if ($this->impor_expor !== 'i' || (! $weight && ! $volume)) {
            return null;
        }

        return max($this->tipo_embarque === 'm' ? $volume : $volume / 0.006, $weight);
    }

    /**
     * Quadro "Status do Embarque" do show de exportação do legado. A NRA só entra quando a regra do legado se aplica
     * (export para os EUA, fechamento na origem, com NRA nos docs, sem BL direto e agente da AIC).
     * "Pagamento Armador Enviado" no legado nunca marca (verificaPagamento tem um contador que nunca sobe): aqui marca
     * quando há ordens de pagamento e nenhuma pendente.
     *
     * @return array<string, bool>
     */
    public function shipmentStatus(): array
    {
        $id = $this->getKey();
        $valid = fn (?string $date) => filled($date) && ! str_starts_with($date, '0000');
        $notes = $this->debitNotes->concat($this->creditNotes);
        $received = $this->charges()->where(fn ($query) => $query->whereHas('receipts')->orWhereHas('boletoPayments'))->exists();
        $orders = $this->paymentOrders()->pluck('status');

        $status = [
            'Booking enviado' => $this->trackings()->where('ref_frase_transborda', 16)->exists(),
            'Embarque confirmado' => $this->departureConfirmations()->exists(),
            'Cobrança enviada' => $this->charges()->exists(),
            'Pagamento cliente recebido' => $received,
            'Recibo enviado' => $received,
            'Pagamento armador enviado' => $orders->isNotEmpty() && $orders->every(fn ($value) => (int) $value !== 0),
            'Pré-aviso enviado' => DB::table('emb_pre_advise')->where('ref_embarque', $id)->exists(),
            'Debit/Credit note enviado' => $valid($this->controle_credit) || $valid($this->controle_debit)
                || ($notes->isNotEmpty() && $notes->every(fn ($note) => (int) $note->status === 1)),
            'Chegou no destino' => $this->arrivalConfirmations()->exists(),
        ];

        if ($this->requiresNra()) {
            $status['NRA'] = DB::table('embarque_nra')->where('embarque_id', $id)->exists();
        }

        return $status;
    }

    /** Embarque::getFlagNra (legado) diferente de 0. */
    private function requiresNra(): bool
    {
        return $this->tipo_fechamento === 'o'
            && $this->impor_expor === 'e'
            && ! $this->bl_direto
            && in_array((int) $this->pessoa_id_representante, [1838, 3548, 10959, 10960, 10961, 11517], true)
            && (int) $this->portoDestino?->ref_pais === 4
            && EmbEmbarqueFile::where('ref_embarque', $this->getKey())->where('ref_file_type', 44)->exists();
    }
}
