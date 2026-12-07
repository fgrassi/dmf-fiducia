<?php

namespace App\Actions\Cobranca\Boleto;

use App\Models\FinCharges;
use App\Models\FinChargesBoletoSicredi;
use Carbon\CarbonImmutable;
use DomainException;

/**
 * SicrediBoletoService::alterar (legado): altera vencimento e desconto do boleto emitido pelas instruções da Sicredi. A API
 * não altera o valor nominal: se o valor mudar, o boleto é baixado e outro é emitido no lugar (mesma parcela).
 */
class ChangeBoleto
{
    public function __construct(
        private SicrediApi $api,
        private CancelBoleto $cancel,
        private IssueBoleto $issue,
    ) {}

    /**
     * @param  array{data_vencimento:?string, valor:float|int|string|null, desconto?:float|int|string|null, data_desconto?:?string}  $data
     * @return array{message:string, warning:bool} `warning`: parte das instruções falhou
     *
     * @throws DomainException
     */
    public function __invoke(FinChargesBoletoSicredi $boleto, array $data, ?int $userId): array
    {
        if ($boleto->status !== 'emitido') {
            throw new DomainException('Só é possível alterar boleto com status emitido.');
        }

        $ourNumber = preg_replace('/\D+/', '', (string) $boleto->nosso_numero);

        if ($ourNumber === '') {
            throw new DomainException('Boleto sem nosso número.');
        }

        $today = today()->toDateString();
        $due = self::day($data['data_vencimento'] ?? null);

        if ($due === '' || $due <= $today) {
            throw new DomainException('A data de vencimento do boleto deve ser posterior ao dia atual.');
        }

        if (! is_numeric($data['valor'] ?? null)) {
            throw new DomainException('Informe o valor do boleto.');
        }

        $value = round((float) $data['valor'], 2);
        $discount = is_numeric($data['desconto'] ?? null) ? round((float) $data['desconto'], 2) : 0.0;
        $discountDate = self::day($data['data_desconto'] ?? null);

        match (true) {
            $value <= 0 => throw new DomainException('O valor do boleto precisa ser maior que zero.'),
            $discount < 0 => throw new DomainException('O desconto não pode ser negativo.'),
            $discount >= $value => throw new DomainException('O desconto precisa ser menor que o valor do boleto.'),
            default => null,
        };

        if ($discount > 0) {
            if ($discountDate === '') {
                throw new DomainException('Informe até quando o desconto vale (dd/mm/aaaa).');
            }

            if ($discountDate < $today || $discountDate > $due) {
                throw new DomainException('A data do desconto fica entre hoje e o vencimento do boleto.');
            }
        } else {
            $discountDate = '';
        }

        $currentDue = self::day($boleto->data_vencimento);
        $currentDiscount = round((float) $boleto->desconto_valor, 2);
        $currentDiscountDate = self::day($boleto->desconto_data);
        $valueChanged = self::cents($value) !== self::cents($boleto->valor);
        $dueChanged = $due !== $currentDue;
        $discountChanged = self::cents($discount) !== self::cents($currentDiscount) || ($discount > 0 && $discountDate !== $currentDiscountDate);

        if (! $valueChanged && ! $dueChanged && ! $discountChanged) {
            throw new DomainException('Nenhum dado foi alterado.');
        }

        if ($valueChanged) {
            return $this->replace($boleto, $due, $value, $discount, $discountDate, $userId);
        }

        $parts = [];
        $failures = [];

        if ($dueChanged) {
            $response = $this->api->command($ourNumber, 'data-vencimento', ['dataVencimento' => $due]);
            logger()->info('[SicrediAlteracao] vencimento nosso='.$ourNumber.' resp='.json_encode($response));

            if ($response['ok']) {
                $boleto->data_vencimento = $due;
                $parts[] = 'vencimento '.self::brazilian($currentDue).' → '.self::brazilian($due);
            } else {
                $failures[] = 'Vencimento: '.SicrediApi::errorMessage($response, 'Falha ao alterar o vencimento.');
            }
        }

        if ($discountChanged && $failures === []) {
            if (self::cents($discount) !== self::cents($currentDiscount) || $discount == 0) {
                $response = $this->api->command($ourNumber, 'desconto', ['valorDesconto1' => $discount]);
                logger()->info('[SicrediAlteracao] desconto nosso='.$ourNumber.' resp='.json_encode($response));

                if ($response['ok']) {
                    $boleto->desconto_valor = $discount > 0 ? $discount : null;
                    $boleto->desconto_data = $discount > 0 ? $boleto->desconto_data : null;
                    $parts[] = 'desconto R$ '.number_format($currentDiscount, 2, ',', '.').' → R$ '.number_format($discount, 2, ',', '.');
                } else {
                    $failures[] = 'Desconto: '.SicrediApi::errorMessage($response, 'Falha ao alterar o desconto.');
                }
            }

            if ($discount > 0 && $discountDate !== $currentDiscountDate && $failures === []) {
                $response = $this->api->command($ourNumber, 'data-desconto', ['data1' => $discountDate]);
                logger()->info('[SicrediAlteracao] data-desconto nosso='.$ourNumber.' resp='.json_encode($response));

                if ($response['ok']) {
                    $boleto->desconto_data = $discountDate;
                    $parts[] = 'desconto válido até '.self::brazilian($discountDate);
                } else {
                    $failures[] = 'Data do desconto: '.SicrediApi::errorMessage($response, 'Falha ao alterar a data do desconto.');
                }
            }
        }

        $boleto->erro_mensagem = $failures === [] ? null : implode(' ', $failures);
        $boleto->save();

        if ($parts === []) {
            throw new DomainException(implode(' ', $failures));
        }

        IssueBoleto::log($boleto->charge, "Alteração Sicredi (nosso número {$ourNumber}): ".implode('; ', $parts).'.', $userId);

        return [
            'message' => 'Instrução enviada à Sicredi: '.implode('; ', $parts).'. O banco processa em seguida; se o PDF ainda mostrar o dado anterior, use Consultar status.'
                .($failures === [] ? '' : ' '.implode(' ', $failures)),
            'warning' => $failures !== [],
        ];
    }

    /**
     * substituirPorValor: baixa o título atual e emite outro com o novo valor, na mesma parcela.
     *
     * @return array{message:string, warning:bool}
     */
    private function replace(FinChargesBoletoSicredi $boleto, string $due, float $value, float $discount, string $discountDate, ?int $userId): array
    {
        $previous = preg_replace('/\D+/', '', (string) $boleto->nosso_numero);
        $charge = FinCharges::find($boleto->ref_charge);

        try {
            ($this->cancel)($boleto, $userId);
        } catch (DomainException $e) {
            throw new DomainException("Para mudar o valor, o boleto atual precisa ser baixado. {$e->getMessage()}");
        }

        if (! $charge) {
            throw new DomainException('O boleto anterior foi baixado, mas a cobrança não foi encontrada para gerar o novo.');
        }

        $index = (int) $boleto->parcela_indice;

        try {
            $new = $this->issue->__invoke($charge, $userId, $due, array_filter([
                'force_new' => true,
                'value' => $value,
                'our_number' => BoletoPayload::replacementReference($charge, $index ?: null),
                'discount' => $discount > 0 ? ['value' => $discount, 'date' => $discountDate] : null,
                'index' => $index ?: null,
            ], fn ($option) => $option !== null))['boleto'];
        } catch (DomainException $e) {
            throw new DomainException("O boleto anterior (nosso número {$previous}) foi baixado, mas o novo não foi gerado. {$e->getMessage()}");
        }

        IssueBoleto::log($charge, "Valor do boleto Sicredi alterado: título {$previous} baixado e novo título {$new->nosso_numero} emitido no valor de R$ ".number_format($value, 2, ',', '.').', vencimento '.self::brazilian($due).'.', $userId);

        return ['message' => "Valor alterado. O boleto anterior foi baixado e um novo foi gerado (nosso número {$new->nosso_numero}).", 'warning' => false];
    }

    /** dataCampoYmd: Y-m-d, ou vazio. */
    public static function day(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $day = substr(trim((string) $value), 0, 10);

        return $day === '0000-00-00' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) ? '' : $day;
    }

    public static function cents(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    public static function brazilian(string $day): string
    {
        return $day === '' ? '' : CarbonImmutable::parse($day)->format('d/m/Y');
    }
}
