<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CotacaoExpo;
use App\Models\CotacaoExpoContainer;
use App\Models\TipoContainer;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/save (legado): grava a cotação, os equipamentos (um de cada) e as taxas de origem da matriz do armador. As validações
 * que só existiam no navegador rodam aqui.
 */
class CreateQuotation
{
    public function __construct(private ImportMatrixValues $import, private QuotationAttributes $attributes) {}

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_expo e `equipamentos` (ids de tipo_container)
     *
     * @throws DomainException
     */
    public function __invoke(array $data, User $user): CotacaoExpo
    {
        $this->attributes->requireFields($data);
        $this->attributes->checkClient($data['pessoa_id']);
        $this->attributes->checkEquipments($data['equipamentos'] ?? []);

        // A ordem em que o legado importa: a das opções da lista, por nome.
        $equipments = TipoContainer::query()
            ->whereKey($data['equipamentos'])
            ->where('tipo_embarque', 'm')
            ->orderBy('nome')
            ->pluck('tipo_container_id');

        throw_if($equipments->isEmpty(), DomainException::class, 'É OBRIGATÓRIO selecionar pelo menos um tipo de equipamento!');

        return DB::transaction(function () use ($data, $user, $equipments) {
            $quotation = CotacaoExpo::create([
                'created_at' => now(),
                'created_by' => $user->getKey(),
                ...$this->attributes->columns($data),
            ]);

            foreach ($equipments as $equipment) {
                CotacaoExpoContainer::create(['cotacao_expo_id' => $quotation->getKey(), 'tipo_container_id' => $equipment, 'quantidade' => 1]);
                ($this->import)($quotation, $equipment);
            }

            return $quotation;
        });
    }
}
