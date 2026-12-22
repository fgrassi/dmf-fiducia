<?php

namespace App\Actions\Booking\Quotation;

use App\Actions\Booking\BookingLog;
use App\Actions\Booking\ChangeStatus;
use App\Actions\Booking\Creation\QuotationPrefill;
use App\Actions\Booking\ExpenseLocks;
use App\Actions\Booking\ExportQuotationReferences;
use App\Actions\Booking\SaveExpense;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use App\Models\Porto;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * booking/atualizaCotacaoImpo, atualizaCotacaoImpoAereo e atualizaCotacaoExpo (legado): vincula uma cotação à reserva que já existe,
 * traz dela os dados do embarque, mexe nas despesas e guarda os valores antigos no rastreamento.
 *
 * Despesas, como no legado e diferente da ação "importar custos": na importação marítima apaga tudo e recria todos os itens (o
 * container que a reserva não tem entra sem equipamento); na aérea apaga e recria só os itens sem container ou dos containers da
 * reserva; na exportação não apaga, atualiza a primeira despesa de mesmo nome com valor diferente e cria as que faltam. Os
 * mínimos só vêm nas despesas por peso/medida (menos na atualização da exportação).
 *
 * Porto diferente: a importação marítima pede justificativa e a exportação recusa (o legado confere só a origem, apesar de a
 * mensagem dele falar em destino).
 *
 * Diferenças do legado, por correção: tudo em transação; reserva com cobrança é recusada nos três tipos (o legado só travava a
 * exportação no servidor); na exportação, despesa que já está com os valores da cotação fica como está (o legado quebrava no meio);
 * porto sem despachante padrão mantém o despachante DMF da reserva (o legado limpava).
 */
class LinkQuotation
{
    /** fin_expenses.ref_unity de peso ou medida (W/M). */
    private const WEIGHT_OR_MEASURE = 3;

    /** Usuário do sistema, autor da atualização de despesa na exportação. */
    private const SYSTEM_USER = 1;

    public function __construct(
        private BookingLog $log,
        private SaveExpense $expenses,
        private ExportQuotationReferences $references,
        private SyncExportQuotationStatus $syncStatus,
        private ExpenseLocks $locks,
    ) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return QuotationPrefill::source((string) $booking->impor_expor, (string) $booking->tipo_embarque) !== null
            && $booking->tipo_embarque !== 's'
            && $booking->finalizado !== ChangeStatus::CANCELLED
            && (! $user->onlyOperation() || $user->onlyOperation() === $booking->impor_expor)
            && ! DB::table('fin_charges')->where('ref_booking', $booking->getKey())->exists();
    }

    /** Na importação marítima, porto diferente do da reserva pede justificativa. A mensagem mostra os dois lados. */
    public function portDifference(Embarque $booking, int $quotationId): ?string
    {
        if ($booking->impor_expor === 'i' && $booking->tipo_embarque !== 'm') {
            return null;
        }

        $quotation = $this->quotation($booking, $quotationId);
        $columns = $booking->impor_expor === 'e' ? ['porto_origem_id' => 'origem'] : ['porto_origem_id' => 'origem', 'porto_destino_id' => 'destino'];
        $differences = collect($columns)
            ->filter(fn (string $label, string $column) => $quotation && (int) $quotation->{$column} !== (int) $booking->{$column})
            ->map(fn (string $label, string $column) => "Porto de {$label}: cotação ".Porto::find($quotation->{$column})?->label.', reserva '.Porto::find($booking->{$column})?->label.'.');

        return $differences->isEmpty() ? null : $differences->implode(' ');
    }

    /** @throws DomainException */
    public function __invoke(Embarque $booking, int $quotationId, User $user, ?string $justification = null): void
    {
        $booking = $booking->fresh();
        throw_unless(self::allows($booking, $user), DomainException::class, 'Esta reserva não aceita vínculo de cotação: confira se ela já tem cobrança, está cancelada ou é de outra operação.');

        $quotation = $this->quotation($booking, $quotationId);
        throw_unless($quotation, DomainException::class, 'Cotação não encontrada.');

        $export = $booking->impor_expor === 'e';
        $difference = $this->portDifference($booking, $quotationId);
        throw_if($difference && $export, DomainException::class, "O porto de origem da cotação é diferente do da reserva. {$difference}");
        throw_if($difference && blank($justification), DomainException::class, 'O porto da cotação é diferente do porto da reserva: informe a justificativa.');

        try {
            DB::transaction(function () use ($booking, $quotation, $quotationId, $user, $justification, $export, $difference) {
                $old = $this->describe($booking);
                $previousExportQuotation = $booking->cotacao_expo_id;

                $booking->forceFill($this->changes($booking, $quotation, $quotationId))->save();

                $export ? $this->mergeExpenses($booking, $quotationId, $user->getKey()) : $this->replaceExpenses($booking, $quotationId, $user->getKey());

                if ($export) {
                    ($this->syncStatus)($previousExportQuotation);
                    ($this->syncStatus)($quotationId);
                }

                $this->log->track(
                    $booking->getKey(),
                    'Cotação Vinculada à Reserva',
                    'A reserva foi vinculada à cotação '.e($this->reference($booking, $quotationId))
                        .' e teve suas despesas e informações atualizadas a partir da mesma. Valores antigos da reserva: <br/>'.$old,
                    $user->getKey(),
                    'a',
                    $difference ? $justification : null,
                );
            });
        } catch (QueryException $e) {
            // O banco recusa apagar despesa que ordem de pagamento, baixa de TA ou capa usam.
            throw_unless($e->getCode() === '23000', $e);

            throw new DomainException('Não foi possível vincular: há ordem de pagamento, baixa de TA ou capa usando as despesas desta reserva. Nada foi alterado.');
        }
    }

    /** Referência da cotação: a da importação é gravada; a da exportação é montada. */
    public function reference(Embarque $booking, int $quotationId): string
    {
        $reference = $booking->impor_expor === 'e'
            ? (($this->references)([$quotationId])[$quotationId] ?? null)
            : $this->quotation($booking, $quotationId)?->referencia;

        return $reference ?: "Cotação {$quotationId}";
    }

    private function quotation(Embarque $booking, int $quotationId): ?object
    {
        [$table, $column] = QuotationPrefill::source($booking->impor_expor, $booking->tipo_embarque);

        return DB::table($table)->where($column, $quotationId)->first();
    }

    /** @return array<string, mixed> o que a cotação grava na reserva */
    private function changes(Embarque $booking, object $quotation, int $quotationId): array
    {
        $column = QuotationPrefill::source($booking->impor_expor, $booking->tipo_embarque)[1];
        $common = [
            $column => $quotationId,
            'vendedor_id' => $quotation->vendedor_id ?: $booking->vendedor_id,
            'porto_origem_id' => $quotation->porto_origem_id,
            'porto_destino_id' => $quotation->porto_destino_id,
        ];

        if ($booking->impor_expor === 'e') {
            $author = DB::table('usuario')->where('usuario_id', $quotation->created_by)->first(['nome', 'fone']);
            $detention = DB::table('armador')->where('armador_id', $quotation->armador_id)->value('free_time_padrao');

            return [
                ...$common,
                'armador_id' => $quotation->armador_id,
                ...($detention ? ['free_time_detention' => $detention] : []),
                'data_validade' => $quotation->validade,
                'via' => $quotation->transbordo,
                'free_time' => $quotation->free_time_destino,
                'de' => $author?->nome,
                'de_fone' => $author?->fone,
                'place_of_receipt' => $quotation->place_of_receipt,
                'destino_final_id' => $quotation->destino_final_id,
            ];
        }

        $broker = DB::table('porto')->where('porto_id', $quotation->porto_destino_id)->value('despachante_id');
        $import = [
            ...$common,
            'pessoa_id_representante' => $quotation->agente_id,
            ...($broker ? ['despachante_dmf_id' => $broker] : []),
        ];

        if ($booking->tipo_embarque === 'a') {
            return [...$import, 'ref_cia_aerea' => $quotation->cia_aerea_id, 'data_validade' => $quotation->validade, 'via' => $quotation->rota];
        }

        return [
            ...$import,
            // Cotação sem armador mantém o da reserva; sem coloader, limpa.
            ...($quotation->armador_id ? ['armador_id' => $quotation->armador_id] : []),
            'coloader_id' => $quotation->coloader_id ?: null,
            'free_time' => $quotation->free_time,
            'data_validade' => $quotation->validade_max,
            'via' => $quotation->transbordo,
            'incoterm_id' => $quotation->incoterm_id,
        ];
    }

    private function replaceExpenses(Embarque $booking, int $quotationId, int $userId): void
    {
        $containers = $this->containers($booking);
        $air = $booking->tipo_embarque === 'a';
        $items = $this->items($booking, $quotationId);

        FinExpensesValues::where('ref_embarque', $booking->getKey())->delete();

        foreach ($items as $item) {
            $carried = $item->tipo_container_id && $containers->contains($item->tipo_container_id);

            if ($air && $item->tipo_container_id && ! $carried) {
                continue;
            }

            $this->create($booking, $item, $userId, $carried ? $item->tipo_container_id : null);
        }
    }

    private function mergeExpenses(Embarque $booking, int $quotationId, int $userId): void
    {
        $containers = $this->containers($booking);
        // Só o que a reserva já tinha antes: o item repetido na cotação cria outra despesa, como no legado.
        $existing = FinExpensesValues::where('ref_embarque', $booking->getKey())->pluck('ref_expense')->unique();

        foreach ($this->items($booking, $quotationId) as $item) {
            $carried = ! $item->tipo_container_id || $containers->contains($item->tipo_container_id);

            if (! $carried) {
                continue;
            }

            if (! $existing->contains($item->despesa_id)) {
                $this->create($booking, $item, $userId, $item->tipo_container_id, hidden: true);

                continue;
            }

            $expense = FinExpensesValues::where('ref_embarque', $booking->getKey())
                ->where('ref_expense', $item->despesa_id)
                // A comparação do SQL do legado: com nulo de um dos lados não conta como diferente.
                ->whereRaw('(buying_rate <> ? or selling_rate <> ?)', [$item->valor_compra, $item->valor_venda])
                ->orderBy('id')
                ->first();

            if (! $expense) {
                continue;
            }

            $values = $this->locks->apply($expense, $this->hiddenFlags((int) $item->despesa_id, [
                ...$this->values($item),
                ...($item->tipo_container_id ? ['ref_equipment' => $item->tipo_container_id] : []),
                'all_in' => $item->all_in,
                'sr_min' => $item->venda_minimo,
                'br_min' => $item->compra_minimo,
            ]));

            // despesa com vínculo financeiro (ExpenseLock): o que o vínculo trava fica como está
            if ($values !== null) {
                $expense->forceFill([...$values, 'updated_by' => self::SYSTEM_USER, 'updated_at' => today()->toDateString()])->save();
            }
        }
    }

    private function create(Embarque $booking, object $item, int $userId, ?int $equipment, bool $hidden = false): void
    {
        $values = [
            ...$this->values($item),
            ...($equipment ? ['ref_equipment' => $equipment] : []),
            ...((int) $item->ref_unity === self::WEIGHT_OR_MEASURE
                ? ['br_min' => $item->compra_minimo ?: null, 'sr_min' => $item->venda_minimo ?: null]
                : []),
        ];

        (new FinExpensesValues)->forceFill([
            ...($hidden ? $this->hiddenFlags((int) $item->despesa_id, $values) : $values),
            'ref_embarque' => $booking->getKey(),
            'ref_expense' => $item->despesa_id,
            'created_by' => $userId,
            'created_at' => today()->toDateString(),
        ])->save();
    }

    /** @return array<string, mixed> */
    private function values(object $item): array
    {
        return [
            'buying_rate' => $item->valor_compra,
            'ref_currency_br' => $item->moeda_compra_id,
            'selling_rate' => $item->valor_venda,
            'ref_currency_sr' => $item->moeda_venda_id,
            'billing' => $item->tipo_cobranca,
        ];
    }

    /** applyRequiredHiddenDocumentFlags (legado), só na exportação. */
    private function hiddenFlags(int $expense, array $values): array
    {
        return $expense === SaveExpense::HIDDEN_FLAGS_EXPENSE
            ? Arr::except($this->expenses->withHiddenDocumentFlags($values), 'profit')
            : $values;
    }

    /** @return Collection<int, int> */
    private function containers(Embarque $booking): Collection
    {
        return DB::table('mercadoria')->where('embarque_id', $booking->getKey())->pluck('tipo_container_id')->filter()->unique();
    }

    /** @return Collection<int, object> itens da cotação com a unidade da despesa */
    private function items(Embarque $booking, int $quotationId): Collection
    {
        [$table, $column] = QuotationPrefill::source($booking->impor_expor, $booking->tipo_embarque);
        $items = "{$table}_item";

        return DB::table("{$items} as i")
            ->leftJoin('fin_expenses as f', 'f.id', '=', 'i.despesa_id')
            ->where("i.{$column}", $quotationId)
            ->orderBy("i.{$items}_id")
            ->get(['i.*', 'f.ref_unity']);
    }

    /** Os valores da reserva antes do vínculo, com os campos que o legado listava em cada tipo. */
    private function describe(Embarque $booking): string
    {
        $name = fn (string $table, string $key, mixed $id, string $column = 'nome') => $id ? DB::table($table)->where($key, $id)->value($column) : null;
        $validity = filled($booking->data_validade) && ! str_starts_with($booking->data_validade, '0000')
            ? Carbon::parse($booking->data_validade)->format('d/m/Y')
            : null;
        $carrier = $name('armador', 'armador_id', $booking->armador_id);
        $agent = $name('pessoa', 'pessoa_id', $booking->pessoa_id_representante);
        $seller = $name('vendedor', 'vendedor_id', $booking->vendedor_id);
        $origin = Porto::find($booking->porto_origem_id)?->label;
        $destination = Porto::find($booking->porto_destino_id)?->label;

        $lines = match ($booking->impor_expor.$booking->tipo_embarque) {
            'em' => [
                'Armador' => $carrier, 'Free Time Detention (origem)' => $booking->free_time_detention, 'Validade' => $validity,
                'Vendedor' => $seller, 'Porto de Origem' => $origin, 'Porto de Destino' => $destination, 'Transbordo' => $booking->via,
                'Free Time (Destino)' => $booking->free_time, 'Responsável pelo Fechamento' => $booking->de,
                'Telefone do Responsável' => $booking->de_fone, 'Place of Receipt' => $booking->place_of_receipt,
                'Final Destination' => $name('destino_final', 'destino_final_id', $booking->destino_final_id, 'endereco'),
            ],
            'ia' => [
                'Cia Aérea' => $name('cia_aerea', 'id', $booking->ref_cia_aerea, 'name'), 'Agente' => $agent, 'Validade' => $validity,
                'Vendedor' => $seller, 'Porto de Origem' => $origin, 'Via' => $booking->via, 'Porto de Destino' => $destination,
            ],
            default => [
                'Armador' => $carrier, 'Agente' => $agent, 'Free Time' => $booking->free_time, 'Validade' => $validity,
                'Vendedor' => $seller, 'Porto de Origem' => $origin, 'Porto de Destino' => $destination, 'Transbordo' => $booking->via,
                'Incoterm' => $name('incoterm', 'incoterm_id', $booking->incoterm_id),
            ],
        };

        return collect($lines)->map(fn (mixed $value, string $label) => "{$label}: ".nl2br(e((string) $value)))->implode('<br/>');
    }
}
