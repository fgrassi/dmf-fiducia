<?php

namespace App\Actions\Cobranca\Maintenance;

use App\Enums\Cobranca\ChargeStatus;
use App\Models\FinCharges;
use App\Models\FinChargesLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * editDataPagamento (legado): o gerente ou o supervisor financeiro altera a data de pagamento (baixa bancária ou por
 * boleto) ou o vencimento do boleto (baixa por boleto) e a mudança fica no histórico da cobrança.
 */
class EditPaymentDate
{
    public const PAYMENT_DATE = 'payment_date';

    public const BOLETO_DUE_DATE = 'payment_confirmation';

    private const LOG = [
        self::PAYMENT_DATE => ['edit_payment_date', 'Data de pagamento'],
        self::BOLETO_DUE_DATE => ['edit_payment_confirmation', 'Vencimento do boleto'],
    ];

    /** usuarioPodeEditarDataPagamento: gerente (financial + manager) ou supervisor (financial + supervisor); o admin passa. */
    public static function allowed(?User $user): bool
    {
        return (bool) $user?->hasLegacyCredential(['manager', 'supervisor']);
    }

    /** O campo só existe na baixa que o grava: a data de pagamento em baixa bancária ou por boleto, o vencimento só no boleto. */
    public static function appliesTo(FinCharges $charge, string $field): bool
    {
        return match ($field) {
            self::PAYMENT_DATE => in_array($charge->status, [ChargeStatus::Paid, ChargeStatus::Boleto], true),
            self::BOLETO_DUE_DATE => $charge->status === ChargeStatus::Boleto,
            default => false,
        };
    }

    public function __invoke(FinCharges $charge, string $field, string $date, ?User $user): FinCharges
    {
        if (! self::allowed($user)) {
            throw new DomainException('Sem permissão para alterar a data de pagamento.');
        }

        if (! isset(self::LOG[$field])) {
            throw new DomainException('Campo inválido.');
        }

        if (! self::appliesTo($charge, $field)) {
            throw new DomainException($field === self::PAYMENT_DATE
                ? 'A data de pagamento só pode ser alterada em IC com baixa bancária ou por boleto.'
                : 'O vencimento do boleto só pode ser alterado em IC com baixa por boleto.');
        }

        $new = CarbonImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));

        if (! $new || $new->format('Y-m-d') !== substr($date, 0, 10)) {
            throw new DomainException('Informe uma data válida.');
        }

        $previous = self::day($charge->getRawOriginal($field));

        if ($previous === $new->toDateString()) {
            return $charge;
        }

        [$action, $label] = self::LOG[$field];

        DB::transaction(function () use ($charge, $field, $new, $previous, $action, $label, $user) {
            $charge->forceFill([$field => $new->toDateString()])->save();

            FinChargesLog::forceCreate([
                'ref_charge' => $charge->id,
                'acao' => $action,
                'historico' => "{$label} alterado de ".self::format($previous).' para '.self::format($new->toDateString()).'.',
                'status_anterior' => $charge->status->value,
                'status_novo' => $charge->status->value,
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]);
        });

        return $charge;
    }

    /** formatarDataBrLog: dd/mm/aaaa, ou "—" sem data. */
    public static function format(?string $date): string
    {
        $date = self::day($date);

        return $date === '' ? '—' : CarbonImmutable::parse($date)->format('d/m/Y');
    }

    private static function day(mixed $value): string
    {
        $day = substr((string) $value, 0, 10);

        return $day === '0000-00-00' ? '' : $day;
    }
}
