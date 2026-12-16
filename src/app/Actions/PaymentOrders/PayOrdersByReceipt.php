<?php

namespace App\Actions\PaymentOrders;

use App\Models\FinPaymentOrder;

/**
 * baixarPorComprovante (legado): reserva que recebeu o comprovante de pagamento do armador fica com as ordens do armador
 * pagas. Ordem cancelada não muda; data e banco pagador já preenchidos não são trocados. Quem chama valida o banco.
 */
class PayOrdersByReceipt
{
    private const PAID = 1;

    private const CANCELED = 2;

    public function __invoke(int $bookingId, string $date, int $payerBankId): void
    {
        $orders = FinPaymentOrder::query()
            ->where('ref_embarque', $bookingId)
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '<>', self::CANCELED))
            ->get();

        foreach ($orders as $order) {
            $current = substr((string) $order->getRawOriginal('payment_date'), 0, 10);

            $order->forceFill([
                'status' => self::PAID,
                'ref_banco' => $order->ref_banco ?: $payerBankId,
                ...(in_array($current, ['', '0000-00-00'], true) ? ['payment_date' => $date] : []),
            ]);

            if ($order->isDirty()) {
                $order->forceFill(['updated_at' => now()->toDateString()])->save();
            }
        }
    }
}
