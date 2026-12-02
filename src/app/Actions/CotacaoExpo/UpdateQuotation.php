<?php

namespace App\Actions\CotacaoExpo;

use App\Actions\Booking\BookingLog;
use App\Models\CotacaoExpo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * cotacaoExpo/show (legado): a edição do cabeçalho e dos equipamentos. No legado cada campo era gravado sozinho; aqui salva tudo de
 * uma vez e reimporta, nos equipamentos que já estavam na cotação, só as matrizes do que mudou: cliente (matriz do cliente) e
 * armador ou porto de origem (taxas de origem do armador). Como no legado, a reimportação cria e sobrescreve itens, mas não apaga
 * os que vieram do cliente, armador ou porto anterior.
 *
 * Os campos que o legado gravava por common/editCampo continuam registrados em rastreabilidade_alteracao. O cliente, o armador, o
 * porto de origem, o destino final e a marca do armador no PDF tinham ação própria e não eram registrados.
 *
 * Diferenças do legado, por correção: valem as obrigatoriedades da criação, e a blacklist é conferida quando o cliente muda.
 * Também vale a regra do LCL: o legado deixava incluir um LCL numa cotação com um único equipamento FCL.
 */
class UpdateQuotation
{
    private const TRACKED = [
        'vendedor_id', 'transit_time', 'frequencia', 'peso', 'volume', 'free_time_destino', 'produto_id', 'effective_date', 'validade',
        'observacao', 'place_of_receipt', 'transbordo', 'porto_destino_id',
    ];

    private const REIMPORTS = [
        'pessoa_id' => [ImportMatrixValues::CLIENT],
        'armador_id' => [ImportMatrixValues::CARRIER],
        'porto_origem_id' => [ImportMatrixValues::CARRIER],
    ];

    public function __construct(
        private QuotationAttributes $attributes,
        private SyncEquipment $equipment,
        private ImportMatrixValues $import,
        private BookingLog $log,
    ) {}

    /**
     * @param  array<string, mixed>  $data  o cabeçalho completo e `equipamentos`, a lista de linhas (ver SyncEquipment)
     *
     * @throws DomainException
     */
    public function __invoke(CotacaoExpo $quotation, array $data, User $user): CotacaoExpo
    {
        $this->attributes->requireFields($data);
        $this->attributes->checkEquipments(array_column($data['equipamentos'] ?? [], 'tipo_container_id'));

        if ((int) $data['pessoa_id'] !== (int) $quotation->pessoa_id) {
            $this->attributes->checkClient($data['pessoa_id']);
        }

        $columns = $this->attributes->columns($data);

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

            // Os equipamentos novos já chegam com a matriz do armador; os que ficaram só reimportam o que o cabeçalho mudou.
            $kept = ($this->equipment)($quotation, $data['equipamentos'], $user);

            if ($sources) {
                foreach ($kept as $equipmentId) {
                    ($this->import)($quotation, $equipmentId, $sources);
                }
            }

            return $quotation;
        });
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function track(CotacaoExpo $quotation, array $old, array $new, User $user): void
    {
        foreach (self::TRACKED as $field) {
            $before = $this->text($old[$field] ?? null);
            $after = $this->text($new[$field]);

            if ($before !== $after) {
                $this->log->fieldChange('cotacao_expo', $field, $quotation->getKey(), $before === '' ? null : $before, $after === '' ? null : $after, $user->getKey());
            }
        }
    }

    /** Números como o banco e o formulário os escrevem diferente (1.5000 e 1.5) são o mesmo valor; as datas em branco do legado são vazias. */
    private function text(mixed $value): string
    {
        $text = (string) $value;

        return match (true) {
            $text === '0000-00-00' => '',
            is_numeric($text) => (string) (float) $text,
            default => $text,
        };
    }
}
