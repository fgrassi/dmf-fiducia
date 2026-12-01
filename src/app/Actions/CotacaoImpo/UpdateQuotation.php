<?php

namespace App\Actions\CotacaoImpo;

use App\Actions\Booking\BookingLog;
use App\Models\CotacaoImpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoImpo/show (legado): a edição do cabeçalho e dos equipamentos. No legado cada campo era gravado sozinho; aqui salva tudo
 * de uma vez e reimporta, nos equipamentos que já estavam na cotação, só as matrizes do que mudou: cliente (matriz do cliente),
 * armador (do armador), agente (do agente) e porto de destino (despachante e armador). Como no legado, a reimportação cria e
 * sobrescreve itens, mas não apaga os que vieram do cliente, armador, agente ou porto anterior.
 *
 * Os campos que o legado gravava por common/editCampo continuam registrados em rastreabilidade_alteracao.
 *
 * Diferenças do legado, por correção: valem as obrigatoriedades da criação, e blacklist, contato do agente e armadores
 * permitidos são conferidos quando o cliente ou o armador mudam (o legado só conferia na troca de um deles).
 */
class UpdateQuotation
{
    private const TRACKED = [
        'vendedor_id', 'fatura', 'porto_origem_id', 'transit_time', 'frequencia', 'incoterm_id', 'free_time', 'ctt_agente',
        'transbordo', 'validade', 'validade_max', 'observacao', 'qtd_bl',
    ];

    private const REIMPORTS = [
        'pessoa_id' => [ImportMatrixValues::CLIENT],
        'armador_id' => [ImportMatrixValues::CARRIER],
        'agente_id' => [ImportMatrixValues::AGENT],
        'porto_destino_id' => [ImportMatrixValues::BROKER, ImportMatrixValues::CARRIER],
    ];

    public function __construct(
        private QuotationAttributes $attributes,
        private SyncEquipment $equipment,
        private ImportMatrixValues $import,
        private BookingLog $log,
    ) {}

    /**
     * @param  array<string, mixed>  $data  o cabeçalho completo; `exibir_cliente` e `equipamentos` (ver SyncEquipment) só mudam se vierem
     *
     * @throws DomainException
     */
    public function __invoke(CotacaoImpo $quotation, array $data, User $user): CotacaoImpo
    {
        $client = $this->attributes->requireFields($data);
        $clientChanged = (int) $data['pessoa_id'] !== (int) $quotation->pessoa_id;

        if ($clientChanged) {
            $this->attributes->checkClient($client, $data);
        }

        if ($clientChanged || (int) $data['armador_id'] !== (int) $quotation->armador_id) {
            $this->attributes->checkCarrier($client, (int) $data['armador_id']);
        }

        $columns = $this->attributes->columns($data);

        if (array_key_exists('exibir_cliente', $data)) {
            $columns['exibir_cliente'] = (bool) $data['exibir_cliente'];
        }

        $sources = collect(self::REIMPORTS)
            ->filter(fn (array $sources, string $column) => (int) $columns[$column] !== (int) $quotation->getRawOriginal($column))
            ->flatten()
            ->unique()
            ->values()
            ->all();

        return DB::transaction(function () use ($quotation, $data, $columns, $sources, $user) {
            $old = $quotation->getRawOriginal();
            $quotation->forceFill($columns)->save();
            $this->track($quotation, $old, $columns, $user);

            // Os equipamentos novos já chegam com todas as matrizes; os que ficaram só reimportam o que o cabeçalho mudou.
            $kept = array_key_exists('equipamentos', $data)
                ? ($this->equipment)($quotation, $data['equipamentos'] ?? [], $user)
                : $quotation->containers()->pluck('tipo_container_id')->all();

            if ($sources) {
                foreach ($kept as $equipmentId) {
                    ($this->import)($quotation, (int) $equipmentId, $sources);
                }
            }

            return $quotation;
        });
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function track(CotacaoImpo $quotation, array $old, array $new, User $user): void
    {
        foreach (self::TRACKED as $field) {
            $before = $this->text($old[$field] ?? null);
            $after = $this->text($new[$field]);

            if ($before !== $after) {
                $this->log->fieldChange('cotacao_impo', $field, $quotation->getKey(), $before === '' ? null : $before, $after, $user->getKey());
            }
        }
    }

    private function text(mixed $value): string
    {
        $text = (string) $value;

        return $text === '0000-00-00' ? '' : $text;
    }
}
