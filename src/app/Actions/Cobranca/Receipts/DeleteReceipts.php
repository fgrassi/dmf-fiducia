<?php

namespace App\Actions\Cobranca\Receipts;

use App\Actions\Cobranca\Items\DeleteItems;
use App\Actions\Cobranca\Maintenance\EditPaymentDate;
use App\Enums\Alert;
use App\Enums\Cobranca\ChargeStatus;
use App\Models\CmnFile;
use App\Models\FinCharges;
use App\Models\FinChargesLog;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * deleteRecibo (legado): remove a baixa da IC. Apaga recibos, declarações, recibos de boleto e arquivos de NF (com os
 * cmn_files), zera os dados da baixa e a cobrança volta para "em aberto". Só o gerente ou supervisor financeiro, o admin e
 * quem tem `excluir_cobranca`; pede justificativa e a confirmação de que os arquivos somem e de que a NFS-e autorizada fica.
 * Bloqueado só com NFS-e em processamento.
 */
class DeleteReceipts
{
    public static function allowed(FinCharges $charge, ?User $user): bool
    {
        return self::userAllowed($user)
            && $charge->status->isSettled()
            && ! DeleteItems::hasNfseInProgress($charge);
    }

    /** usuarioPodeRemoverBaixa: o mesmo perfil do recálculo de cobrança baixada, mais quem já podia excluir a IC. */
    public static function userAllowed(?User $user): bool
    {
        return EditPaymentDate::allowed($user) || (bool) $user?->hasLegacyCredential('excluir_cobranca');
    }

    /** cobrancaTemArquivosRemocaoBaixa: há o que a remoção da baixa apaga. */
    public static function hasFiles(FinCharges $charge): bool
    {
        return $charge->receipts()->exists()
            || $charge->boletoPayments()->exists()
            || $charge->nfFiles()->exists()
            || DB::table('recibo_boleto')->where('cobranca_id', $charge->id)->exists();
    }

    /**
     * @throws DomainException
     */
    public function __invoke(FinCharges $charge, ?User $user, string $justification = '', bool $confirmFiles = false, bool $confirmNfse = false): void
    {
        if (! self::userAllowed($user)) {
            throw new DomainException('Somente gerente financeiro, supervisor financeiro ou admin podem remover a baixa.');
        }

        if ($charge->status === ChargeStatus::Open) {
            throw new DomainException('A cobrança já está em aberto.');
        }

        if (DeleteItems::hasNfseInProgress($charge)) {
            throw new DomainException('Não é possível remover a baixa enquanto houver NFS-e em processamento.');
        }

        $justification = trim($justification);

        if ($justification === '') {
            throw new DomainException('Informe a justificativa para remover a baixa.');
        }

        $hasFiles = self::hasFiles($charge);

        if ($hasFiles && ! $confirmFiles) {
            throw new DomainException('Confirme que os arquivos e documentos da baixa serão excluídos.');
        }

        $hasNfse = DeleteItems::hasIssuedNfse($charge);

        if ($hasNfse && ! $confirmNfse) {
            throw new DomainException('Confirme que a NFS-e autorizada permanece após a remoção da baixa.');
        }

        $message = "O recibo/declaração referente ao embarque {$charge->embarque->booking}, HBL {$charge->bl?->bl} foi excluído pelo usuário "
            .$user->getFilamentName().' em '.now()->format('H:i:s d/m/Y').". Justificativa: {$justification}";

        $paths = DB::transaction(function () use ($charge, $user, $justification, $hasFiles, $hasNfse, $message) {
            [$status, $paths] = $this->reopen($charge);

            FinChargesLog::forceCreate([
                'ref_charge' => $charge->id,
                'acao' => 'remocao_baixa',
                'historico' => "Justificativa: {$justification}. Remoção de baixa / recibo. Status voltou para em aberto."
                    .($hasFiles ? ' Recibos, declarações, recibos de boleto e arquivos de NF foram excluídos.' : '')
                    .($hasNfse ? ' NFS-e autorizada permanece.' : ''),
                'status_anterior' => $status,
                'status_novo' => ChargeStatus::Open->value,
                'created_at' => now(),
                'created_by' => $user->getKey(),
            ]);

            DB::table('rastreamento')->insert([
                'assunto' => 'Recibo/Declaração Excluída',
                'evento' => 'd',
                'historico' => $message,
                'ref_embarque' => $charge->ref_booking,
                'created_at' => now()->toDateString(),
                'created_time' => now()->format('H:i:s'),
                'created_by' => $user->getKey(),
            ]);

            return $paths;
        });

        self::deleteFiles($paths);

        Alert::ReceiptDeleted->sendTemplate(['mensagem' => $message], $charge->ref_booking);
    }

    /**
     * excluirDocumentosBaixaCobranca + o reset da IC: apaga os documentos da baixa e deixa a cobrança em aberto sem os dados
     * dela. Chamar dentro de uma transação e apagar os arquivos de NF do disco (`deleteFiles`) só depois do commit.
     *
     * @return array{0:int, 1:list<string>} o status que a IC tinha e os arquivos de NF a apagar do disco
     */
    public function reopen(FinCharges $charge): array
    {
        $status = $charge->status;

        foreach ([$charge->receipts()->get(), $charge->boletoPayments()->get()] as $rows) {
            foreach ($rows as $row) {
                $row->delete();
                CmnFile::whereKey($row->ref_file)->delete();
            }
        }

        foreach (DB::table('recibo_boleto')->where('cobranca_id', $charge->id)->get() as $row) {
            DB::table('recibo_boleto')->where('recibo_boleto_id', $row->recibo_boleto_id)->delete();
            CmnFile::whereKey($row->arquivo_id)->delete();
        }

        $paths = [];

        foreach ($charge->nfFiles()->get() as $note) {
            $paths[] = 'nfcobranca/'.$note->arquivo;
            $note->delete();
        }

        $charge->forceFill([
            'status' => ChargeStatus::Open,
            'payment_date' => null,
            'payment_confirmation' => null,
            'received_value' => null,
            'ref_bank' => null,
            'interest' => null,
            'fine' => null,
            'tax_boleto' => null,
            ...($status === ChargeStatus::ManualSettlement ? ['obs' => null] : []),
        ])->save();

        return [$status->value, $paths];
    }

    /** @param list<string> $paths */
    public static function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if ($path !== 'nfcobranca/') {
                Storage::disk('tracking_uploads')->delete($path);
            }
        }
    }
}
