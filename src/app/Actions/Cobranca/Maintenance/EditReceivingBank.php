<?php

namespace App\Actions\Cobranca\Maintenance;

use App\Enums\Cobranca\ChargeStatus;
use App\Models\FinCharges;
use App\Models\FinChargesLog;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * editBancoRecebimento (legado): o gerente ou o supervisor financeiro informa ou corrige o banco do recebimento da baixa manual
 * (a baixa manual não pede banco; o arquivo contábil precisa dele) e a mudança fica no histórico da cobrança.
 */
class EditReceivingBank
{
    public function __invoke(FinCharges $charge, int $bankId, ?User $user): FinCharges
    {
        if (! EditPaymentDate::allowed($user)) {
            throw new DomainException('Sem permissão para alterar o banco do recebimento.');
        }

        if ($charge->status !== ChargeStatus::ManualSettlement) {
            throw new DomainException('O banco do recebimento só pode ser informado em IC com baixa manual.');
        }

        $bank = DB::table('cmn_banks')->where('id', $bankId)->first();

        if (! $bank) {
            throw new DomainException('Informe um banco válido.');
        }

        if ((int) $charge->ref_bank === $bankId) {
            return $charge;
        }

        $previous = $charge->ref_bank ? self::name(DB::table('cmn_banks')->where('id', $charge->ref_bank)->first()) : '—';

        DB::transaction(function () use ($charge, $bank, $bankId, $previous, $user) {
            $charge->forceFill(['ref_bank' => $bankId])->save();

            FinChargesLog::forceCreate([
                'ref_charge' => $charge->id,
                'acao' => 'edit_ref_bank',
                'historico' => 'Banco do recebimento alterado de '.$previous.' para '.self::name($bank).'.',
                'status_anterior' => $charge->status->value,
                'status_novo' => $charge->status->value,
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]);
        });

        return $charge;
    }

    /** CmnBanks::__toString: "nome (número)". */
    public static function name(?object $bank): string
    {
        return $bank && filled($bank->name) ? "{$bank->name} ({$bank->bank_number})" : '';
    }
}
