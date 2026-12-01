<?php

namespace App\Actions\CotacaoImpo;

use App\Models\CotacaoImpo;
use App\Models\CotacaoImpoArquivo;
use App\Models\CotacaoImpoItem;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * cotacaoImpo/pdf (legado): antes do PDF as matrizes de cada equipamento gravado são importadas de novo. Se alguma despesa foi
 * criada ou mudou de custo ou de venda, o PDF não sai e as despesas são mostradas para revisão (o que foi importado fica
 * gravado). Sem mudança, o arquivo vai para uploads/cotacao_impo do tracking e é registrado em cotacao_impo_arquivo.
 *
 * Por correção, a mudança é a que sobra depois das quatro matrizes: o legado comparava a cada uma, então a despesa em duas
 * matrizes com valores diferentes bloqueava o PDF para sempre, e só as mudanças da última matriz com alguma eram listadas.
 */
class GenerateQuotationPdf
{
    public function __construct(private ImportMatrixValues $matrices, private QuotationPdf $pdf) {}

    /** @return array{file: ?CotacaoImpoArquivo, changes: array<string, list<string>>} as mudanças são por nome de equipamento */
    public function __invoke(CotacaoImpo $quotation, User $user): array
    {
        $changes = $this->reimport($quotation);

        if ($changes) {
            return ['file' => null, 'changes' => $changes];
        }

        $name = str_replace('/', '-', "cotacao_impo_{$quotation->referencia}_".now()->format('Ymdhis').'.pdf');
        Storage::disk('tracking_uploads')->put(CotacaoImpoArquivo::DIRECTORY."/{$name}", $this->pdf->render($quotation)->Output('', 'S'));

        return [
            'file' => CotacaoImpoArquivo::create([
                'cotacao_impo_id' => $quotation->getKey(),
                'arquivo' => $name,
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]),
            'changes' => [],
        ];
    }

    /** @return array<string, list<string>> */
    private function reimport(CotacaoImpo $quotation): array
    {
        $values = fn () => $quotation->items()->get()
            ->mapWithKeys(fn (CotacaoImpoItem $item) => [$item->getKey() => [$item->getRawOriginal('valor_compra'), $item->getRawOriginal('valor_venda')]])
            ->all();
        $before = $values();
        $equipment = $quotation->containers()->with('equipment')->orderBy('cotacao_impo_container_id')->get()->unique('tipo_container_id');

        foreach ($equipment as $row) {
            ($this->matrices)($quotation, (int) $row->tipo_container_id);
        }

        $after = $values();
        $changed = array_keys(array_filter($after, fn (array $value, int $id) => ($before[$id] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

        return $quotation->items()->with(['expense.unity', 'equipment'])->whereKey($changed)->orderBy('cotacao_impo_item_id')->get()
            ->groupBy(fn (CotacaoImpoItem $item) => (string) $item->equipment?->nome)
            ->map(fn ($items) => $items->map(fn (CotacaoImpoItem $item) => (string) $item->expense?->label)->all())
            ->all();
    }
}
