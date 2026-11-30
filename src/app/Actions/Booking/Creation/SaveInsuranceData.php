<?php

namespace App\Actions\Booking\Creation;

use App\Models\Embarque;
use App\Models\InsuranceConfirmation;

/**
 * insurance_confirmation (seguro/update do legado): seguradora, valores e moedas da reserva de seguro. Em branco, grava 0 no valor
 * e a moeda 1, como o legado. Quem já foi habilitado para cobrança continua habilitado.
 */
class SaveInsuranceData
{
    /** coluna do valor => coluna da moeda */
    public const AMOUNTS = [
        'valor_fatura' => 'ref_currency_fatura',
        'valor_frete' => 'ref_currency_frete',
        'despesas' => 'ref_currency_despesa',
    ];

    /** @param  array<string, mixed>  $data  ref_cia_seguro e as colunas de AMOUNTS */
    public function __invoke(Embarque $booking, array $data, int $userId): InsuranceConfirmation
    {
        $confirmation = InsuranceConfirmation::query()->where('ref_embarque', $booking->getKey())->orderBy('id')->first()
            ?? (new InsuranceConfirmation)->forceFill([
                'ref_embarque' => $booking->getKey(),
                'control' => 0,
                'created_by' => $userId,
                'created_at' => today()->toDateString(),
            ]);

        $values = ['ref_cia_seguro' => ($data['ref_cia_seguro'] ?? null) ?: $confirmation->ref_cia_seguro];

        foreach (self::AMOUNTS as $amount => $currency) {
            $values[$amount] = (float) ($data[$amount] ?? 0);
            $values[$currency] = ($data[$currency] ?? null) ?: 1;
        }

        $confirmation->forceFill($values)->save();

        return $confirmation;
    }
}
