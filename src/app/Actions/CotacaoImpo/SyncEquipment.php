<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Booking\BookingLog;
use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoContainer;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * adicionaContainer, removeEquipamento, a quantidade e a marca IMO de cotacaoImpo/show (legado). O equipamento novo importa as
 * matrizes, o removido leva junto as despesas dele e a troca da marca IMO reimporta a matriz do armador.
 */
class SyncEquipment
{
    public function __construct(private ImportMatrixValues $import, private BookingLog $log) {}

    /**
     * @param  array<array{tipo_container_id: int|string, quantidade?: int|string|null, flag_imo?: bool|int|string|null}>  $equipment  a lista completa
     * @return list<int> os equipamentos que já estavam na cotação e continuam
     */
    public function __invoke(CotacaoImpo $quotation, array $equipment, User $user): array
    {
        $current = $this->saved($quotation);
        $wanted = collect($equipment)->keyBy(fn (array $row) => (int) $row['tipo_container_id']);

        foreach ($current->keys()->diff($wanted->keys()) as $type) {
            $quotation->containers()->where('tipo_container_id', $type)->delete();
            $quotation->items()->where('tipo_container_id', $type)->delete();
        }

        $kept = [];

        foreach ($wanted as $type => $row) {
            $values = ['quantidade' => (int) ($row['quantidade'] ?? 1), 'flag_imo' => (bool) ($row['flag_imo'] ?? false)];
            $container = $current->get($type);

            if (! $container) {
                CotacaoImpoContainer::create(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $type, ...$values]);
                ($this->import)($quotation, $type);

                continue;
            }

            $imoChanged = (bool) $container->flag_imo !== $values['flag_imo'];
            $this->update($container, $values, $user);

            if ($imoChanged) {
                ($this->import)($quotation, $type, [ImportMatrixValues::CARRIER]);
            }

            $kept[] = $type;
        }

        return $kept;
    }

    /**
     * As linhas de equipamento por tipo. A cotação antiga não tem nenhuma: grava as que a tela mostra, tiradas das despesas (o
     * legado gravava ao abrir a cotação).
     *
     * @return Collection<int, CotacaoImpoContainer>
     */
    private function saved(CotacaoImpo $quotation): Collection
    {
        $rows = $quotation->containers()->get();

        if ($rows->isEmpty()) {
            $rows = $quotation->equipamentos()->map(fn (CotacaoImpoContainer $row) => CotacaoImpoContainer::create([
                'cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $row->tipo_container_id, 'quantidade' => 1, 'flag_imo' => false,
            ]));
        }

        return $rows->toBase()->keyBy(fn (CotacaoImpoContainer $row) => (int) $row->tipo_container_id);
    }

    /** @param  array{quantidade: int, flag_imo: bool}  $values */
    private function update(CotacaoImpoContainer $container, array $values, User $user): void
    {
        $before = ['quantidade' => (int) $container->quantidade, 'flag_imo' => (int) $container->flag_imo];
        $container->forceFill($values)->save();

        foreach ($before as $field => $old) {
            if ($old !== (int) $values[$field]) {
                $this->log->fieldChange('cotacao_impo_container', $field, $container->getKey(), (string) $old, (string) (int) $values[$field], $user->getKey());
            }
        }
    }
}
