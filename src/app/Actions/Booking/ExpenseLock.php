<?php

namespace App\Actions\Booking;

/**
 * FinExpensesValues::canEdit*, can Delete e get*BlockReason (legado): o que a despesa tem de vínculo financeiro e o que isso trava.
 * Custo trava com Ordem de Pagamento, Ordem de Pagamento Outros, Capa de Processo ou Baixa de TA; a venda, com Instrução de
 * Cobrança, Capa de Processo, Credit Note ou Debit Note. A liberação do Financeiro reabre a venda quando o único vínculo de
 * venda é a Instrução de Cobrança.
 */
final class ExpenseLock
{
    /** A liberação encerrada: o que a despesa grava quando a venda é ajustada. */
    public const RELEASE_RESET = ['edicao_liberada' => 0, 'edicao_liberada_justificativa' => null, 'edicao_liberada_por' => null, 'edicao_liberada_em' => null];

    private const IDENTIFICATION_COLUMNS = ['ref_expense', 'ref_equipment', 'ref_bl', 'ref_container', 'ref_due_to', 'billing', 'ctrl', 'ctrl2', 'ctrl3', 'all_in', 'flag_exw', 'mostra_agente'];

    private const COST_COLUMNS = ['ref_currency_br', 'buying_rate', 'buying_rate_perc', 'br_min'];

    private const SALE_COLUMNS = ['ref_currency_sr', 'selling_rate', 'selling_rate_perc', 'sr_min', 'agreement'];

    /**
     * @param  list<string>  $cost  vínculos que travam o custo
     * @param  list<string>  $sale  vínculos que travam a venda
     * @param  bool  $hasCharge  há Instrução de Cobrança
     * @param  bool  $otherSale  há Credit Note, Debit Note ou Capa de Processo (receita): a liberação não vale
     * @param  bool  $chargesOpen  todas as ICs estão em aberto e sem NFS-e em processamento
     */
    public function __construct(
        public readonly array $cost = [],
        public readonly array $sale = [],
        public readonly bool $hasCharge = false,
        public readonly bool $otherSale = false,
        public readonly bool $chargesOpen = false,
        public readonly bool $released = false,
        public readonly ?string $releaseReason = null,
    ) {}

    private function releasable(): bool
    {
        return $this->hasCharge && ! $this->otherSale;
    }

    public function canEditCost(): bool
    {
        return $this->cost === [];
    }

    /** A liberação só vale enquanto as ICs seguem em aberto: IC baixada ou com NFS-e em processamento no meio do caminho a derruba. */
    public function canEditSale(): bool
    {
        return ($this->released && $this->releasable() && $this->chargesOpen) || $this->sale === [];
    }

    public function canEdit(): bool
    {
        return $this->canEditCost() || $this->canEditSale();
    }

    /** Exclusão e campos de identificação (tipo, due to, BL, billing...) ficam travados com qualquer vínculo. */
    public function canDelete(): bool
    {
        return $this->links() === [];
    }

    public function canEditIdentification(): bool
    {
        return $this->canDelete();
    }

    /** @return list<string> colunas que o vínculo trava: quem grava a despesa devolve o valor anterior delas */
    public function lockedColumns(): array
    {
        return [
            ...($this->canEditIdentification() ? [] : self::IDENTIFICATION_COLUMNS),
            ...($this->canEditCost() ? [] : self::COST_COLUMNS),
            ...($this->canEditSale() ? [] : self::SALE_COLUMNS),
        ];
    }

    /** podeLiberarEdicao */
    public function canRelease(): bool
    {
        return ! $this->released && $this->releasable() && $this->chargesOpen;
    }

    public function costReason(): string
    {
        return $this->cost === [] ? '' : 'O custo não pode ser alterado porque a despesa está vinculada a '.self::list($this->cost).'.';
    }

    public function saleReason(): string
    {
        if ($this->canEditSale()) {
            return '';
        }

        return 'A venda não pode ser alterada porque a despesa está vinculada a '.self::list($this->sale).'.'
            .($this->releasable() && ! $this->released ? ' O Financeiro pode liberar a edição.' : '')
            .($this->released ? ' A liberação do Financeiro não vale mais porque a Instrução de Cobrança deixou de estar em aberto.' : '');
    }

    public function deleteReason(): string
    {
        return $this->links() === [] ? '' : 'Esta despesa não pode ser excluída porque está vinculada a '.self::list($this->links()).'.';
    }

    /** getEditBlockReason: vazio enquanto algo da despesa pode ser editado. */
    public function editReason(): string
    {
        return $this->canEdit() ? '' : trim($this->costReason().' '.$this->saleReason());
    }

    /** Ajuda da linha: a liberação, o que ficou travado numa edição parcial ou o motivo do bloqueio total. */
    public function help(): string
    {
        return match (true) {
            $this->released && $this->canEditSale() => 'Edição da venda liberada pelo Financeiro.'.($this->releaseReason ? " Justificativa: {$this->releaseReason}" : '').' Ao salvar, a liberação será encerrada.',
            ! $this->canEdit() => $this->editReason(),
            ! $this->canEditCost() || ! $this->canEditSale() => trim($this->costReason().' '.$this->saleReason()),
            default => '',
        };
    }

    /** @return list<string> venda primeiro, depois o custo sem repetir (getVinculosFinanceiros) */
    private function links(): array
    {
        return array_values(array_unique([...$this->sale, ...$this->cost]));
    }

    /** @param  list<string>  $items */
    private static function list(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? $last : implode(', ', $items).' e '.$last;
    }
}
