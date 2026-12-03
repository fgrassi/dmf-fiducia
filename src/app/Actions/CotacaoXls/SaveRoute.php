<?php

namespace App\Actions\CotacaoXls;

use App\Models\CotacaoXlsItem;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoXls/editArmador, editAgente, editOrigem, editDestino, editValidade e editValidadeFinal (legado): grava a rota e, quando
 * muda o armador, garante a observação dele no tarifário.
 *
 * Diferença do legado, por correção: as matrizes são reimportadas quando muda qualquer dado que elas usam (armador, agente, origem
 * ou destino); o legado só reimportava ao trocar o destino, e a troca de armador deixava a rota sem as taxas dele.
 */
class SaveRoute
{
    private const MATRIX_INPUTS = ['armador_id', 'agente_id', 'porto_origem_id', 'porto_destino_id'];

    public function __construct(private CarrierNotes $notes, private ImportMatrices $import) {}

    /**
     * @param  array<string, mixed>  $data  colunas de cotacao_xls_item
     *
     * @throws DomainException
     */
    public function __invoke(CotacaoXlsItem $route, array $data): CotacaoXlsItem
    {
        throw_if(blank($data['armador_id'] ?? null), DomainException::class, 'Informe o armador.');

        return DB::transaction(function () use ($route, $data) {
            $route->fill([
                'armador_id' => $data['armador_id'],
                'agente_id' => ($data['agente_id'] ?? null) ?: null,
                'porto_origem_id' => ($data['porto_origem_id'] ?? null) ?: null,
                'porto_destino_id' => ($data['porto_destino_id'] ?? null) ?: null,
                'validade' => ($data['validade'] ?? null) ?: null,
                'validade_final' => ($data['validade_final'] ?? null) ?: null,
            ]);

            $changed = $route->isDirty(self::MATRIX_INPUTS);
            $route->save();

            if ($route->wasChanged('armador_id')) {
                $this->notes->ensure((int) $route->cotacao_xls_id, (int) $route->armador_id);
            }

            if ($changed) {
                ($this->import)($route);
            }

            return $route;
        });
    }
}
