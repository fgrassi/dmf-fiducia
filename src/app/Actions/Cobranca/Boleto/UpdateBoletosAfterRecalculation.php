<?php

namespace App\Actions\Cobranca\Boleto;

use App\Models\FinCharges;
use App\Models\FinChargesBoletoSicredi;
use App\Models\FinClientsBoleto;
use DomainException;

/**
 * SicrediBoletoService::atualizarValorAposRecalculo (legado): ajusta os boletos emitidos ao valor da cobrança já recalculada,
 * com o vencimento informado (ou o do próprio boleto). O desconto fica, salvo se não couber mais no valor ou na data. Valor
 * diferente baixa o título e emite outro (ChangeBoleto).
 */
class UpdateBoletosAfterRecalculation
{
    public function __construct(private ChangeBoleto $change, private IssueBoleto $issue) {}

    /**
     * @param  ?string  $due  Y-m-d posterior a hoje, ou null para manter o vencimento de cada boleto
     * @return array{ok:bool, skipped:bool, message:string} `skipped`: não havia o que atualizar
     */
    public function __invoke(FinCharges $charge, ?int $userId, ?string $due = null): array
    {
        $charge = $charge->fresh();
        $issued = FinChargesBoletoSicredi::allIssued($charge->id);

        if ($issued->isEmpty()) {
            return $this->reissueSettled($charge, $userId, $due);
        }

        $total = BoletoPayload::value($charge);

        if ($total <= 0) {
            return ['ok' => false, 'skipped' => false, 'message' => 'Valor recalculado inválido para atualizar o boleto.'];
        }

        $installments = FinClientsBoleto::installmentsFor($charge);
        $byIndex = $installments === [] ? [] : array_combine(range(1, count($installments)), BoletoPayload::split($total, $installments));
        $today = today()->toDateString();
        $messages = [];
        $failed = 0;

        foreach ($issued as $boleto) {
            $index = (int) $boleto->parcela_indice;
            $label = $index > 0 ? "Parcela {$index}" : 'Boleto';

            if ($index > 0 && ! isset($byIndex[$index])) {
                $failed++;
                $messages[] = "{$label} sem percentual cadastrado. Boleto mantido.";

                continue;
            }

            $value = round($index > 0 ? $byIndex[$index] : $total, 2);
            $currentDue = ChangeBoleto::day($boleto->data_vencimento);
            $newDue = filled($due) ? $due : $currentDue;

            if ($newDue === '' || $newDue <= $today) {
                $failed++;
                $messages[] = "{$label} com vencimento ".($newDue === '' ? 'não informado' : ChangeBoleto::brazilian($newDue)).' não foi atualizado. A data precisa ser posterior a hoje.';

                continue;
            }

            $discount = round((float) $boleto->desconto_valor, 2);
            $discountDate = ChangeBoleto::day($boleto->desconto_data);
            $discountDropped = $discount > 0 && ($discount >= $value || $discountDate === '' || $discountDate < $today || $discountDate > $newDue);

            if ($discountDropped) {
                [$discount, $discountDate] = [0.0, ''];
            }

            if (ChangeBoleto::cents($value) === ChangeBoleto::cents($boleto->valor) && ! $discountDropped && $newDue === $currentDue) {
                continue;
            }

            try {
                ($this->change)($boleto, ['data_vencimento' => $newDue, 'valor' => $value, 'desconto' => $discount, 'data_desconto' => $discountDate], $userId);
            } catch (DomainException $e) {
                $failed++;
                $messages[] = "{$label}: {$e->getMessage()}";

                continue;
            }

            $messages[] = "{$label} atualizado para R$ ".number_format($value, 2, ',', '.')
                .($newDue !== $currentDue ? ', vencimento '.ChangeBoleto::brazilian($newDue) : '').'.'
                .($discountDropped ? ' O desconto anterior não coube no novo valor e foi retirado.' : '');
        }

        return $messages === []
            ? ['ok' => true, 'skipped' => true, 'message' => '']
            : ['ok' => $failed === 0, 'skipped' => false, 'message' => implode(' ', $messages)];
    }

    /**
     * reemitirLiquidadosAposRecalculo: boleto liquidado não pode ser alterado na Sicredi. Quando só restam liquidados (a IC
     * baixada foi reaberta para o recálculo), emite título novo com o valor recalculado, um por parcela.
     *
     * @return array{ok:bool, skipped:bool, message:string}
     */
    private function reissueSettled(FinCharges $charge, ?int $userId, ?string $due): array
    {
        $settled = FinChargesBoletoSicredi::allSettled($charge->id);

        if ($settled->isEmpty()) {
            return ['ok' => true, 'skipped' => true, 'message' => ''];
        }

        if (blank($due) || $due <= today()->toDateString()) {
            return ['ok' => false, 'skipped' => false, 'message' => 'Boleto não reemitido. A data de vencimento deve ser posterior ao dia atual.'];
        }

        $installments = FinClientsBoleto::installmentsFor($charge);
        $total = BoletoPayload::value($charge);

        if (count($installments) >= 2 && $total <= 0) {
            return ['ok' => false, 'skipped' => false, 'message' => 'Valor recalculado inválido para reemitir o boleto.'];
        }

        $values = count($installments) >= 2 ? BoletoPayload::split($total, $installments) : [null];
        $messages = [];
        $failed = 0;

        foreach ($values as $i => $value) {
            $index = count($installments) >= 2 ? $i + 1 : null;
            $label = $index ? "Parcela {$index}" : 'Boleto liquidado';

            try {
                $new = $this->issue->__invoke($charge, $userId, $due, array_filter([
                    'force_new' => true,
                    'index' => $index,
                    'value' => $value,
                    'our_number' => BoletoPayload::replacementReference($charge, $index),
                ], fn ($option) => $option !== null))['boleto'];
                $messages[] = "{$label} ".($index ? 'reemitida' : 'reemitido')." com o valor recalculado (nosso número {$new->nosso_numero}), vencimento ".ChangeBoleto::brazilian($due).'.';
                IssueBoleto::log($charge, "Boleto Sicredi liquidado reemitido após recálculo (nosso número {$new->nosso_numero}), vencimento ".ChangeBoleto::brazilian($due).'.', $userId);
            } catch (DomainException $e) {
                $failed++;
                $messages[] = "{$label} não pôde ser reemitido. {$e->getMessage()}";
            }
        }

        return ['ok' => $failed === 0, 'skipped' => false, 'message' => implode(' ', $messages)];
    }
}
