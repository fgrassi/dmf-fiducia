<?php

namespace App\Actions\Seguro;

use App\Actions\Booking\BookingLog;
use App\Actions\Booking\ChangeStatus;
use App\Actions\Booking\Creation\SaveInsuranceData;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * seguro/atualizaCotacaoSeguro (legado): vincula a cotação de seguro à reserva e traz dela o vendedor, os portos, a observação e os
 * valores (fatura, frete e despesas, na moeda da cotação). Os valores antigos ficam no rastreamento.
 *
 * Diferenças do legado, por correção: com cobrança o legado não fazia nada e respondia "Sucesso"; aqui recusa com mensagem. Cotação
 * sem vendedor mantém o da reserva, e o texto do rastreamento é escapado. O custo (despesa de seguro) continua na ação "Importar
 * custos da cotação" da aba Despesas.
 */
class LinkInsuranceQuotation
{
    public function __construct(private SaveInsuranceData $insuranceData, private BookingLog $log) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return $booking->tipo_embarque === 's'
            && (! $user->onlyOperation() || $user->onlyOperation() === $booking->impor_expor)
            && $booking->finalizado !== ChangeStatus::CANCELLED
            && ! DB::table('fin_charges')->where('ref_booking', $booking->getKey())->exists();
    }

    /** @throws DomainException */
    public function __invoke(Embarque $booking, int $quotationId, User $user): void
    {
        throw_unless(self::allows($booking, $user), DomainException::class, 'Só reserva de seguro sem cobrança, não cancelada e de uma operação sua aceita cotação.');
        $userId = $user->getKey();

        $quotation = DB::table('cotacao_seguro')->where('cotacao_seguro_id', $quotationId)->first();
        throw_unless($quotation, DomainException::class, 'Cotação de seguro não encontrada.');

        DB::transaction(function () use ($booking, $quotation, $userId) {
            $old = $this->describe($booking);

            $booking->forceFill([
                'cotacao_seguro_id' => $quotation->cotacao_seguro_id,
                'observacaoint' => (string) $quotation->observacao,
                ...array_filter([
                    'vendedor_id' => $quotation->vendedor_id,
                    'porto_origem_id' => $quotation->porto_origem_id,
                    'porto_destino_id' => $quotation->porto_destino_id,
                ]),
            ])->save();

            ($this->insuranceData)($booking, [
                'valor_fatura' => $quotation->valor_fob,
                'valor_frete' => $quotation->valor_frete,
                'despesas' => $quotation->despesas,
                ...array_fill_keys(SaveInsuranceData::AMOUNTS, $quotation->moeda_id),
            ], $userId);

            $this->log->track(
                $booking->getKey(),
                'Cotação Vinculada à Reserva',
                'A reserva foi vinculada à cotação '.e((string) ($quotation->referencia ?: $quotation->cotacao_seguro_id))
                    .' e teve suas despesas e informações atualizadas a partir da mesma. Valores antigos da reserva: <br/>'.$old,
                $userId,
                'a',
            );
        });

        $booking->unsetRelation('insuranceConfirmation');
    }

    private function describe(Embarque $booking): string
    {
        $name = fn (string $table, string $key, mixed $id) => $id ? DB::table($table)->where($key, $id)->value('nome') : null;
        $confirmation = DB::table('insurance_confirmation')->where('ref_embarque', $booking->getKey())->orderBy('id')->first();

        return collect([
            'Vendedor' => $name('vendedor', 'vendedor_id', $booking->vendedor_id),
            'Porto de Origem' => $name('porto', 'porto_id', $booking->porto_origem_id),
            'Porto de Destino' => $name('porto', 'porto_id', $booking->porto_destino_id),
            'Observações' => $booking->observacaoint,
        ])
            ->merge(array_filter([
                'Valor da Fatura' => $confirmation?->valor_fatura,
                'Valor do Frete' => $confirmation?->valor_frete,
                'Despesas' => $confirmation?->despesas,
            ], fn (mixed $value) => (float) $value > 0))
            ->map(fn (mixed $value, string $label) => "<br/>{$label}: ".e((string) $value))
            ->implode('');
    }
}
