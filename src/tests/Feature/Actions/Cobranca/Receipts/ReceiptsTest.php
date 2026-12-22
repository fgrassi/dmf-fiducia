<?php

namespace Tests\Feature\Actions\Cobranca\Receipts;

use App\Actions\Cobranca\Documents\ReceiptPdf;
use App\Actions\Cobranca\Nfse\EmissionGroups;
use App\Actions\Cobranca\Receipts\CalculateReceiptValues;
use App\Actions\Cobranca\Receipts\DeleteReceipts;
use App\Actions\Cobranca\Receipts\EditReceiptValue;
use App\Actions\Cobranca\Receipts\GenerateReceipts;
use App\Actions\Cobranca\Receipts\SendReceipts;
use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Alert;
use App\Enums\Cobranca\ChargeStatus;
use App\Models\FinCharges;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use TCPDF;
use Tests\Concerns\BuildsCharges;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ReceiptsTest extends TestCase
{
    use BuildsCharges;
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-27 09:30');
        Storage::fake('tracking_uploads');
    }

    /** @param list<array> $groups */
    private function emissionGroups(array $groups): void
    {
        $this->mock(EmissionGroups::class)->shouldReceive('__invoke')->andReturn($groups);
    }

    private function pdf(): TCPDF
    {
        return tap(Mockery::mock(TCPDF::class), fn ($pdf) => $pdf->shouldReceive('Output')->andReturn('%PDF-fake'));
    }

    private function receipt(FinCharges $charge, ?float $value = null): int
    {
        $file = DB::table('cmn_files')->insertGetId(['name' => 'recibo_x'.uniqid()]);

        return DB::table('fin_payment_receipt')->insertGetId(['ref_charge' => $charge->id, 'ref_file' => $file, 'valor' => $value]);
    }

    public function test_single_receipt_without_groups_is_stored_and_sent(): void
    {
        $this->emissionGroups([]);
        $charge = $this->charge();
        $this->mock(ReceiptPdf::class)->shouldReceive('render')->once()->withArgs(fn ($c, $id, $items, $total, $extras) => $items === null && $total === null && $extras === true)->andReturn([$this->pdf(), 150.0]);
        $this->mock(SendReceipts::class)->shouldReceive('__invoke')->once()->withArgs(fn ($c, $files) => $files === ['recibo_dmf2026'.DB::table('fin_payment_receipt')->value('id').'.pdf']);

        $result = app(GenerateReceipts::class)($charge);

        $receipt = DB::table('fin_payment_receipt')->first();
        $file = DB::table('cmn_files')->first();
        $this->assertSame([150.0, $file->id, "recibo_dmf2026{$receipt->id}"], [(float) $receipt->valor, $receipt->ref_file, $file->name]);
        $this->assertSame(sha1((string) $file->id), $file->uid);
        Storage::disk('tracking_uploads')->assertExists("recibo/{$file->name}.pdf");
        $this->assertSame([[], null], [$result['groups'], $result['warning']]);
    }

    public function test_one_receipt_per_group_with_iof_and_extras_on_the_residual_group(): void
    {
        $groups = [
            ['operation_id' => 1, 'item_ids' => [1], 'total' => 100.0, 'residual' => false],
            ['operation_id' => 2, 'item_ids' => [2], 'total' => 50.0, 'residual' => true],
        ];
        $this->emissionGroups($groups);
        $charge = $this->charge();
        $this->mock(ReceiptPdf::class)->shouldReceive('render')->twice()->andReturnUsing(
            fn ($c, $id, $items, $total, $extras) => [$this->pdf(), $extras ? $total + 10 : $total],
        );
        $this->mock(SendReceipts::class)->shouldReceive('__invoke')->once()->withArgs(fn ($c, $files) => count($files) === 2);

        app(GenerateReceipts::class)($charge);

        $this->assertSame([100.0, 60.0], DB::table('fin_payment_receipt')->orderBy('id')->pluck('valor')->map(fn ($v) => (float) $v)->all());
    }

    public function test_without_residual_the_last_group_carries_the_extras(): void
    {
        $this->emissionGroups([
            ['operation_id' => 1, 'item_ids' => [1], 'total' => 100.0, 'residual' => false],
            ['operation_id' => 2, 'item_ids' => [2], 'total' => 50.0, 'residual' => false],
        ]);
        $seen = [];
        $this->mock(ReceiptPdf::class)->shouldReceive('render')->twice()->andReturnUsing(function ($c, $id, $items, $total, $extras) use (&$seen) {
            $seen[] = $extras;

            return [$this->pdf(), $total];
        });
        $this->mock(SendReceipts::class)->shouldReceive('__invoke')->once();

        app(GenerateReceipts::class)($this->charge());

        $this->assertSame([false, true], $seen);
    }

    public function test_group_failure_still_issues_a_single_receipt_and_warns(): void
    {
        $this->mock(EmissionGroups::class)->shouldReceive('__invoke')->andThrow(new DomainException('sem despesa'));
        $this->mock(ReceiptPdf::class)->shouldReceive('render')->once()->andReturn([$this->pdf(), 10.0]);
        $this->mock(SendReceipts::class)->shouldReceive('__invoke')->once();

        $result = app(GenerateReceipts::class)($this->charge());

        $this->assertSame('Baixa concluída, mas falhou ao fatiar recibos/NFSe: sem despesa', $result['warning']);
        $this->assertSame(1, DB::table('fin_payment_receipt')->count());
    }

    public function test_replace_redraws_the_same_file_with_all_items_and_does_not_email(): void
    {
        $charge = $this->charge();
        $id = $this->receipt($charge, 1.0);
        $this->mock(ReceiptPdf::class)->shouldReceive('render')->once()->withArgs(fn ($c, $rid, $items, $total, $extras) => $rid === $id && $items === null && $total === null)->andReturn([$this->pdf(), 99.0]);
        $this->mock(SendReceipts::class)->shouldNotReceive('__invoke');

        app(GenerateReceipts::class)->replace($charge, $id, 7);

        $this->assertSame([99.0, 1], [(float) DB::table('fin_payment_receipt')->value('valor'), DB::table('cmn_files')->count()]);
        $log = DB::table('fin_charges_log')->first();
        $this->assertSame(['recria_pdf', 'PDF do recibo gerado novamente.', 7], [$log->acao, $log->historico, (int) $log->created_by]);
    }

    public function test_calculate_values_for_a_single_receipt_sums_received_interest_fine_minus_discount(): void
    {
        $charge = $this->charge(['received_value' => 1000, 'interest' => 10, 'fine' => 20, 'discount' => 5]);
        $id = $this->receipt($charge);

        $this->assertSame([$id => 1025.0], app(CalculateReceiptValues::class)($charge));
        $this->assertSame(1025.0, (float) DB::table('fin_payment_receipt')->value('valor'));
    }

    public function test_calculate_values_for_several_receipts_follows_the_groups(): void
    {
        $charge = $this->charge(['interest' => 10, 'fine' => 20]);
        [$a, $b] = [$this->receipt($charge), $this->receipt($charge)];
        $this->emissionGroups([
            ['operation_id' => 1, 'item_ids' => [1], 'total' => 100.0, 'residual' => false],
            ['operation_id' => 2, 'item_ids' => [2], 'total' => 50.0, 'residual' => false],
        ]);

        $this->assertSame([$a => 100.0, $b => 80.0], app(CalculateReceiptValues::class)($charge));
    }

    public function test_calculate_values_refuses_when_receipts_and_groups_differ(): void
    {
        $charge = $this->charge();
        $this->receipt($charge);
        $this->receipt($charge);
        $this->emissionGroups([['operation_id' => 1, 'item_ids' => [1], 'total' => 100.0, 'residual' => false]]);

        $this->expectExceptionMessage('quantidade de recibos (2) difere dos grupos de NFS-e (1)');

        app(CalculateReceiptValues::class)($charge);
    }

    public function test_edit_receipt_value_parses_pt_br_and_clears_when_empty(): void
    {
        $charge = $this->charge();
        $id = $this->receipt($charge);

        app(EditReceiptValue::class)($charge, $id, '1.234,56');
        $this->assertSame(1234.56, (float) DB::table('fin_payment_receipt')->value('valor'));

        app(EditReceiptValue::class)($charge, $id, '');
        $this->assertNull(DB::table('fin_payment_receipt')->value('valor'));

        $this->expectExceptionMessage('Valor do recibo inválido.');
        app(EditReceiptValue::class)($charge, $id, 'abc');
    }

    public function test_delete_receipts_reopens_the_charge_clears_the_settlement_and_removes_every_document(): void
    {
        $charge = $this->charge(['status' => 3, 'payment_date' => '2026-10-20', 'payment_confirmation' => '2026-10-21', 'received_value' => 900, 'ref_bank' => 4, 'interest' => 1, 'fine' => 2, 'tax_boleto' => 5, 'obs' => 'baixa manual']);
        $this->receipt($charge);
        $boletoFile = DB::table('cmn_files')->insertGetId(['name' => 'decl']);
        DB::table('fin_payment_boleto')->insert(['ref_file' => $boletoFile, 'ref_charge' => $charge->id, 'due_to' => '2026-10-27']);
        $boletoReceiptFile = DB::table('cmn_files')->insertGetId(['name' => 'recibo_boleto']);
        DB::table('recibo_boleto')->insert(['cobranca_id' => $charge->id, 'arquivo_id' => $boletoReceiptFile]);
        DB::table('fin_charges_arquivo_nota')->insert(['cobranca_id' => $charge->id, 'arquivo' => 'nf.pdf']);
        Storage::disk('tracking_uploads')->put('nfcobranca/nf.pdf', '%PDF');

        app(DeleteReceipts::class)($charge, $this->user('manager'), ' Baixa lançada no cliente errado ', confirmFiles: true);

        $charge->refresh();
        $this->assertSame(ChargeStatus::Open, $charge->status);
        $this->assertSame([null, null, null, null, null, null, null, null], [$charge->payment_date, $charge->payment_confirmation, $charge->received_value, $charge->ref_bank, $charge->interest, $charge->fine, $charge->tax_boleto, $charge->obs]);
        $this->assertSame(0, DB::table('fin_payment_receipt')->count() + DB::table('fin_payment_boleto')->count() + DB::table('recibo_boleto')->count() + DB::table('fin_charges_arquivo_nota')->count() + DB::table('cmn_files')->count());
        Storage::disk('tracking_uploads')->assertMissing('nfcobranca/nf.pdf');
        $log = DB::table('fin_charges_log')->first();
        $this->assertSame([3, 0], [$log->status_anterior, $log->status_novo]);
        $this->assertStringStartsWith('Justificativa: Baixa lançada no cliente errado. Remoção de baixa / recibo.', $log->historico);
        $this->assertStringContainsString('Justificativa: Baixa lançada no cliente errado', DB::table('rastreamento')->value('historico'));
        $this->assertSame('Recibo/Declaração Excluída', DB::table('rastreamento')->value('assunto'));
        $this->assertSame(['Recibo/Declaração Excluída'], $this->sentSubjects()->all());
    }

    public function test_delete_receipts_keeps_the_obs_of_a_bank_settlement(): void
    {
        $charge = $this->charge(['status' => 1, 'obs' => 'observação da cobrança']);

        app(DeleteReceipts::class)($charge, $this->user('supervisor'), 'motivo');

        $this->assertSame('observação da cobrança', $charge->refresh()->obs);
    }

    public function test_delete_receipts_asks_for_the_justification_and_for_each_confirmation(): void
    {
        $charge = $this->charge(['status' => 1]);
        $this->receipt($charge);
        $manager = $this->user('manager');

        $this->assertRefused($charge, $manager, 'Informe a justificativa para remover a baixa.');
        $this->assertRefused($charge, $manager, 'Confirme que os arquivos e documentos da baixa serão excluídos.', 'motivo');

        DB::table('fin_charges_nfse')->insert(['ref_charge' => $charge->id, 'id_externo' => 'x', 'status' => 'autorizada']);
        $this->assertRefused($charge, $manager, 'Confirme que a NFS-e autorizada permanece após a remoção da baixa.', 'motivo', confirmFiles: true);
        $this->assertSame(1, DB::table('fin_payment_receipt')->count());

        app(DeleteReceipts::class)($charge, $manager, 'motivo', true, true);

        $this->assertSame(ChargeStatus::Open, $charge->refresh()->status);
        $this->assertSame('autorizada', DB::table('fin_charges_nfse')->value('status'));
        $this->assertStringEndsWith('Recibos, declarações, recibos de boleto e arquivos de NF foram excluídos. NFS-e autorizada permanece.', DB::table('fin_charges_log')->value('historico'));
    }

    public function test_delete_receipts_is_refused_without_permission_open_status_or_with_nfse_in_progress(): void
    {
        $charge = $this->charge(['status' => 1]);
        $this->receipt($charge);

        $this->assertRefused($charge, $this->user('financial'), 'Somente gerente financeiro, supervisor financeiro ou admin podem remover a baixa.', 'motivo', true);
        $this->assertRefused($this->charge(['status' => 0], ['embarque_id' => 11]), $this->user('manager'), 'A cobrança já está em aberto.', 'motivo');

        DB::table('fin_charges_nfse')->insert(['ref_charge' => $charge->id, 'id_externo' => 'x', 'status' => 'processando']);
        $this->assertRefused($charge, $this->user('manager'), 'Não é possível remover a baixa enquanto houver NFS-e em processamento.', 'motivo', true);
        $this->assertSame(1, DB::table('fin_payment_receipt')->count());
    }

    public function test_who_can_remove_a_settlement(): void
    {
        $charge = $this->charge(['status' => 1]);

        foreach (['manager' => true, 'supervisor' => true, 'admin' => true, 'excluir_cobranca' => true, 'financial' => false] as $credential => $allowed) {
            $this->assertSame($allowed, DeleteReceipts::allowed($charge, $this->user($credential)), $credential);
        }
    }

    private function assertRefused(FinCharges $charge, $user, string $message, string $justification = '', bool $confirmFiles = false): void
    {
        try {
            app(DeleteReceipts::class)($charge, $user, $justification, $confirmFiles);
            $this->fail('Esperava DomainException.');
        } catch (DomainException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    public function test_the_receipts_email_goes_to_collection_and_the_client_contacts_with_the_files_attached(): void
    {
        $this->emissionGroups([]);
        Storage::disk('tracking_uploads')->put('recibo/a.pdf', '%PDF-a');
        Storage::disk('tracking_uploads')->put('recibo/b.pdf', '%PDF-b');
        DB::table('pessoa')->insert(['pessoa_id' => 5, 'nome' => 'Cliente <A>', 'razao_social' => '']);
        DB::table('fin_contato_cobranca')->insert(['ref_pessoa' => 5, 'email' => 'cliente@exemplo.com', 'descr' => 'Contato', 'created_by' => 1, 'created_at' => now()]);
        $charge = $this->charge(booking: ['cliente_id' => 5, 'invoice' => "INV\n1"]);

        app(SendReceipts::class)($charge, ['a.pdf', 'b.pdf']);

        $this->assertSame(['DMF Logistics: Recibos de Pagamento : BKG10 - INV 1 - Cliente <A>'], $this->sentSubjects()->all());
        $this->assertEqualsCanonicalizing(['cobranca@dmflog.com.br', 'cliente@exemplo.com'], $this->sentRecipients());
        $this->assertStringContainsString('encontrará os Recibos Originais de Pagamento gerados através', $this->sentHtml());
        $this->assertStringContainsString('A NFS-e correspondente será enviada em e-mail separado', $this->sentHtml());
    }

    public function test_the_receipts_email_text_saved_on_the_email_page_replaces_the_default_and_the_resend_drops_the_nfse_notice(): void
    {
        $this->emissionGroups([]);
        Storage::disk('tracking_uploads')->put('recibo/a.pdf', '%PDF-a');
        app(UpdateNoticeSetting::class)(Alert::ReceiptsSent, ['subject' => 'Recibo {{reserva}}', 'body' => '<p>Anexo {{recibos}}.</p>{{aviso_nfse}}']);

        app(SendReceipts::class)($this->charge(), ['a.pdf'], resend: true);

        $this->assertSame(['Recibo BKG10'], $this->sentSubjects()->all());
        $this->assertSame('<p>Anexo o Recibo Original.</p>', $this->sentHtml());
    }
}
