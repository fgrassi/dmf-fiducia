<?php

namespace App\Actions\PaymentOrders;

use App\Models\FinPaymentOrder;
use DomainException;

/** editBancoPagador (legado): define a conta da DMF de onde saiu o pagamento da ordem. */
class SetPayerBank
{
    /** @throws DomainException */
    public function __invoke(FinPaymentOrder $order, int $bankId): FinPaymentOrder
    {
        if (! FinPaymentOrder::isPayerBank($bankId)) {
            throw new DomainException('Informe um banco pagador válido.');
        }

        $order->forceFill(['ref_banco' => $bankId])->save();

        return $order;
    }
}
