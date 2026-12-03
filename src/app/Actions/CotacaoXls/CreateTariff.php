<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXls;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** cotacaoXls/create (legado): o tarifário do cliente com uma rota por armador escolhido e os equipamentos escolhidos em cada uma. */
class CreateTariff
{
    public function __construct(private AddCarrier $carriers) {}

    /**
     * @param  list<int|string>  $carrierIds
     * @param  list<int|string>  $equipmentIds
     *
     * @throws DomainException
     */
    public function __invoke(?int $clientId, array $carrierIds, array $equipmentIds, User $user): CotacaoXls
    {
        $carriers = DB::table('armador')->whereIn('armador_id', $carrierIds)->pluck('armador_id')->map(fn ($id) => (int) $id);
        $equipments = DB::table('tipo_container')->whereIn('tipo_container_id', $equipmentIds)->pluck('tipo_container_id')->map(fn ($id) => (int) $id);

        throw_unless($clientId, DomainException::class, 'Selecione o cliente.');
        throw_if($carriers->isEmpty(), DomainException::class, 'Selecione ao menos um armador.');
        throw_if($equipments->isEmpty(), DomainException::class, 'Selecione ao menos um equipamento.');

        return DB::transaction(function () use ($clientId, $carriers, $equipments, $user) {
            $quotation = CotacaoXls::create(['cliente_id' => $clientId, 'created_at' => now(), 'created_by' => $user->getKey()]);

            // Na ordem dos ids, como o legado os lia do banco.
            foreach ($carriers->sort()->values() as $carrier) {
                $this->carriers->route($quotation, $carrier, $equipments->sort()->values()->all());
            }

            return $quotation;
        });
    }
}
