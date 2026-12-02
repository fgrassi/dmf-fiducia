<?php

namespace App\Actions\CotacaoExpo;

use App\Actions\Booking\BookingLog;
use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoContainer;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * adicionaContainer, removeEquipamento e a quantidade de cotacaoExpo/show (legado). O equipamento novo importa as taxas de origem
 * do armador, e o removido leva junto as despesas dele.
 */
class SyncEquipment
{
    public function __construct(private ImportMatrixValues $import, private BookingLog $log) {}

    /**
     * @param  array<array{tipo_container_id: int|string, quantidade?: int|string|null}>  $equipment  a lista completa
     * @return list<int> os equipamentos que já estavam na cotação e continuam
     */
    public function __invoke(CotacaoExpo $quotation, array $equipment, User $user): array
    {
        $current = $this->saved($quotation);
        $wanted = collect($equipment)->keyBy(fn (array $row) => (int) $row['tipo_container_id']);

        foreach ($current->keys()->diff($wanted->keys()) as $type) {
            $quotation->containers()->where('tipo_container_id', $type)->delete();
            $quotation->items()->where('tipo_container_id', $type)->delete();
        }

        $kept = [];

        foreach ($wanted as $type => $row) {
            $quantity = (int) ($row['quantidade'] ?? 1);
            $container = $current->get($type);

            if (! $container) {
                CotacaoExpoContainer::create(['cotacao_expo_id' => $quotation->getKey(), 'tipo_container_id' => $type, 'quantidade' => 1]);
                ($this->import)($quotation, $type);

                continue;
            }

            $this->updateQuantity($container, $quantity, $user);
            $kept[] = $type;
        }

        return $kept;
    }

    /**
     * As linhas de equipamento por tipo. A cotação antiga não tem nenhuma: grava as que a tela mostra, tiradas das despesas (o
     * legado gravava ao abrir a cotação).
     *
     * @return Collection<int, CotacaoExpoContainer>
     */
    private function saved(CotacaoExpo $quotation): Collection
    {
        $rows = $quotation->containers()->get();

        if ($rows->isEmpty()) {
            $rows = $quotation->equipamentos()->map(fn (CotacaoExpoContainer $row) => CotacaoExpoContainer::create([
                'cotacao_expo_id' => $quotation->getKey(), 'tipo_container_id' => $row->tipo_container_id, 'quantidade' => 1,
            ]));
        }

        return $rows->toBase()->keyBy(fn (CotacaoExpoContainer $row) => (int) $row->tipo_container_id);
    }

    private function updateQuantity(CotacaoExpoContainer $container, int $quantity, User $user): void
    {
        $before = (int) $container->quantidade;
        $container->forceFill(['quantidade' => $quantity])->save();

        if ($before !== $quantity) {
            $this->log->fieldChange('cotacao_expo_container', 'quantidade', $container->getKey(), (string) $before, (string) $quantity, $user->getKey());
        }
    }
}
