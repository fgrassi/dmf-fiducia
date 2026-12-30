<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Creation\BookingParties;
use App\Actions\Booking\Creation\CreateBooking;
use App\Actions\Booking\UpdateBooking;
use App\Models\Embarque;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BookingCreationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class UpdateBookingTest extends TestCase
{
    use BookingCreationFixture;
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBookingFixture();
        Storage::fake('tracking_uploads');
    }

    public function test_syncs_the_contacts_of_the_parties_on_the_screen_and_keeps_a_linked_contact_that_left_the_company_register(): void
    {
        $booking = $this->booking();
        $added = $this->contactOf($this->client, 7);
        $other = $this->row('usuario', ['nome' => 'De outra empresa', 'status' => 1]);
        DB::table('usuario')->where('usuario_id', $this->contact)->update(['status' => 0]);
        DB::table('embarque_contato_notify')->insert(['embarque_id' => $booking->getKey(), 'usuario_id' => $other]);

        $this->update($booking, ['contacts' => ['cliente' => [$this->contact, $added, $other]]]);

        $this->assertEqualsCanonicalizing([$this->contact, $added], app(BookingParties::class)->linkedContacts($booking, 'cliente'));
        $this->assertSame([$other], app(BookingParties::class)->linkedContacts($booking, 'notify'), 'parte fora da tela não muda');
    }

    public function test_updates_adds_and_removes_goods_keeping_the_columns_the_screen_does_not_show(): void
    {
        $good = ['nome' => 'Peças', 'quantidade' => 1, 'tipo_container_id' => $this->equipment, 'quimico' => 0];
        $booking = $this->booking(['goods' => [$good, [...$good, 'nome' => 'Sai']]]);
        [$kept, $removed] = DB::table('mercadoria')->orderBy('mercadoria_id')->pluck('mercadoria_id')->all();
        DB::table('mercadoria')->where('mercadoria_id', $kept)->update(['gross_weight' => 12.5, 'temperatura' => -18, 'quimico' => 1, 'carga_perigosa' => 1]);
        $other = $this->row('tipo_container', ['nome' => "40' HC", 'tipo_embarque' => 'm']);

        // Trocar o equipamento e desmarcar "Químico?" escondem a temperatura e a carga perigosa.
        $this->update($booking, ['goods' => [
            [...$good, 'mercadoria_id' => $kept, 'quantidade' => 3, 'tipo_container_id' => $other],
            [...$good, 'nome' => 'Nova'],
        ]]);

        $this->assertDatabaseMissing('mercadoria', ['mercadoria_id' => $removed]);
        $this->assertDatabaseHas('mercadoria', ['mercadoria_id' => $kept, 'quantidade' => 3, 'gross_weight' => 12.5, 'temperatura' => null, 'carga_perigosa' => null]);
        $this->assertDatabaseHas('mercadoria', ['embarque_id' => $booking->getKey(), 'nome' => 'Nova']);
        $this->assertSame(2, DB::table('mercadoria')->count());
    }

    public function test_only_a_change_of_an_existing_desired_arrival_is_recorded(): void
    {
        $booking = $this->booking();

        $this->update($booking, ['chegada_desejada' => '2026-12-10']);
        $this->assertDatabaseMissing('rastreamento', ['assunto' => 'Modificação do ETA Desejado']);

        $this->update($booking->fresh(), ['chegada_desejada' => '2026-12-18']);

        $this->assertDatabaseHas('rastreamento', ['assunto' => 'Modificação do ETA Desejado', 'historico' => 'O ETA Desejado foi alterado de 10/12/2026 para 18/12/2026']);
    }

    public function test_changing_the_export_validity_needs_a_justification_that_is_logged_and_mailed_with_the_file(): void
    {
        $booking = $this->export();

        try {
            $this->updateExport($booking, ['data_validade' => '2027-03-31']);
            $this->fail('A validade mudou sem justificativa.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('justificativa', $e->getMessage());
        }

        $this->updateExport($booking, [
            'data_validade' => '2027-03-31',
            'justificativa_validade' => 'Renegociado',
            'arquivo_validade' => UploadedFile::fake()->create('novo frete.pdf', 10),
        ]);

        $this->assertDatabaseHas('rastreamento', ['ref_embarque' => $booking->getKey(), 'assunto' => 'Alteração da Data de Validade da Cotação', 'historico' => 'Renegociado']);
        $this->assertDatabaseHas('emb_embarque_files', ['ref_embarque' => $booking->getKey(), 'ref_file_type' => 45]);
        $file = DB::table('cmn_files')->value('name');
        $this->assertStringEndsWith('_novo_frete.pdf', $file);
        Storage::disk('tracking_uploads')->assertExists("docs_emb/{$file}");
        $this->assertContains('Alteração da Data de Validade da Cotação - EXP-1 - ', $this->sentSubjects()->all());
    }

    public function test_anticipating_the_etd_or_changing_the_ship_of_an_insured_export_warns_about_the_policy(): void
    {
        $ship = $this->row('navio', ['nome' => 'UM']);
        $booking = $this->export(['navio_id' => $ship, 'saida_prevista' => '2026-12-20']);

        $this->updateExport($booking, ['navio_id' => $ship, 'saida_prevista' => '2026-12-10']);
        $this->assertSame([], $this->policyWarnings(), 'sem seguro cobrado não há apólice a ajustar');

        $this->row('fin_expenses_values', ['ref_embarque' => $booking->getKey(), 'ref_expense' => 79, 'selling_rate' => 50]);
        $this->updateExport($booking, ['navio_id' => $ship, 'saida_prevista' => '2026-12-15']);
        $this->assertSame([], $this->policyWarnings(), 'adiar o ETD não avisa');

        $this->updateExport($booking, ['navio_id' => $this->row('navio', ['nome' => 'DOIS']), 'saida_prevista' => '2026-12-05']);
        $this->assertCount(2, $this->policyWarnings());
    }

    public function test_the_direct_bl_collect_notice_goes_only_when_the_booking_starts_to_match(): void
    {
        $booking = $this->export();
        $notices = fn () => $this->sentSubjects()->filter(fn (string $subject) => str_contains($subject, 'BL DIRETO'))->count();

        $this->updateExport($booking, ['bl_direto' => 1, 'tipo_frete' => 'c']);
        $this->updateExport($booking, ['bl_direto' => 1, 'tipo_frete' => 'c']);

        $this->assertSame(1, $notices());
    }

    public function test_contracting_the_insurance_later_creates_the_insurance_booking_once(): void
    {
        $booking = $this->booking(['insurance' => 'n']);

        $this->update($booking, ['insurance' => 's']);
        $this->update($booking, ['insurance' => 's']);

        $this->assertSame(1, Embarque::where('tipo_embarque', 's')->count());
        $this->assertSame(1, (int) $booking->fresh()->ctr_seguro);
    }

    public function test_mandatory_insurance_is_justified_once(): void
    {
        $booking = $this->booking(['insurance' => 's']);
        DB::table('pessoa')->where('pessoa_id', $this->client)->update(['seguro_obrigatorio' => 's']);
        DB::table('embarque')->where('embarque_id', $booking->getKey())->update(['ctr_seguro' => null]);

        try {
            $this->update($booking, ['insurance' => 'n']);
            $this->fail('Salvou sem justificativa.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('justifique', $e->getMessage());
        }

        $this->update($booking, ['insurance' => 'n', 'justificativa_seguro' => 'Apólice própria']);
        $this->update($booking, ['insurance' => 'n']);

        $this->assertSame(1, DB::table('rastreamento')->where('justificativa', 'Apólice própria')->count());
    }

    public function test_the_dmf_broker_follows_only_a_change_of_destination_port(): void
    {
        $chosen = $this->row('despachante', ['nome' => 'ANTIGO']);
        $default = $this->row('despachante', ['nome' => 'PADRAO']);
        $booking = $this->booking();
        DB::table('embarque')->where('embarque_id', $booking->getKey())->update(['despachante_dmf_id' => $chosen]);
        DB::table('porto')->where('porto_id', $this->destination)->update(['despachante_id' => $default]);

        $same = $this->update($booking, ['despachante_dmf_id' => $default]);
        $this->assertSame($chosen, (int) $same->despachante_dmf_id);

        $santos = $this->row('porto', ['nome' => 'SANTOS', 'uncode' => 'BRSSZ', 'ref_pais' => 1, 'tipo' => 'p', 'despachante_id' => $default]);
        $moved = $this->update($booking, ['porto_destino_id' => $santos]);
        $this->assertSame($default, (int) $moved->despachante_dmf_id);
    }

    public function test_the_ce_mercante_date_and_the_history_snapshot_follow_only_real_changes(): void
    {
        $booking = $this->booking(['ce_mercante' => '111']);
        DB::table('embarque')->where('embarque_id', $booking->getKey())->update(['data_ce_mercante' => '2026-01-01 00:00:00']);
        $snapshots = fn () => DB::table('hist_embarque')->where(['embarque_id' => $booking->getKey(), 'noperacao' => 'U'])->count();

        $same = $this->update($booking, ['ce_mercante' => '111', 'invoice' => 'X']);
        $this->assertSame(['2026-01-01 00:00:00', 0], [$same->data_ce_mercante, $snapshots()]);

        $changed = $this->update($booking, ['ce_mercante' => '222', 'saida_prevista' => '2026-12-05']);
        $this->assertNotSame('2026-01-01 00:00:00', $changed->data_ce_mercante);
        $this->assertSame(['2026-12-05', 1], [$changed->etd_inicial, $snapshots()]);

        $postponed = $this->update($booking, ['saida_prevista' => '2026-12-09']);
        $this->assertSame('2026-12-05', $postponed->etd_inicial, 'o ETD inicial não muda');
    }

    public function test_a_reviewed_import_only_mails_the_matrix_expenses_it_did_not_launch(): void
    {
        $good = ['nome' => 'Peças', 'quantidade' => 1, 'tipo_container_id' => $this->equipment, 'quimico' => 0];
        $booking = $this->booking(['goods' => [$good]]);
        DB::table('embarque')->where('embarque_id', $booking->getKey())->update(['revisao_despesas' => 's']);
        $expense = $this->row('fin_expenses', ['name' => 'AGENCY', 'operation_type' => 'b']);
        $this->row('matriz_despesa_pessoa', ['created_at' => '2026-01-01', 'created_by' => 1, 'due_from' => '2026-01-01', 'ref_currency' => 2, 'billing' => 'c', 'pessoa_id' => $this->agent, 'ref_expense' => $expense, 'expense_value' => 30]);

        $this->update($booking);

        $this->assertSame(0, DB::table('fin_expenses_values')->count());
        $this->assertContains('Revisão de Reserva: IMP1-26 - DESPESAS NÃO IMPORTADAS', $this->sentSubjects()->all());
        $this->assertStringContainsString('<td>AGENCY</td><td>Cliente/Agente</td>', $this->sentHtml());
    }

    public function test_the_special_instruction_is_replaced_but_never_erased_by_a_blank_field(): void
    {
        $booking = $this->export(['instrucao_especial' => 'Primeira']);

        $this->updateExport($booking, ['instrucao_especial' => 'Segunda']);
        $this->updateExport($booking, ['instrucao_especial' => null]);

        $this->assertSame(['Segunda'], DB::table('instrucao_especial_embarque')->pluck('instrucao')->all());
    }

    private ?int $exportContact = null;

    private function booking(array $overrides = []): Embarque
    {
        return app(CreateBooking::class)($this->bookingData($overrides), 'i', 'm', $this->author);
    }

    private function export(array $overrides = []): Embarque
    {
        return app(CreateBooking::class)($this->exportData($overrides), 'e', 'm', $this->author);
    }

    /** O que a tela de edição manda: os dados da criação com o que o teste muda. */
    private function update(Embarque $booking, array $overrides = []): Embarque
    {
        $data = $this->bookingData(['booking' => $booking->fresh()->booking, ...$overrides]);

        if (! array_key_exists('goods', $overrides)) {
            unset($data['goods']);
        }

        return app(UpdateBooking::class)($booking, $data, $this->author);
    }

    private function updateExport(Embarque $booking, array $overrides): Embarque
    {
        $data = $this->exportData(['booking' => $booking->booking, ...$overrides]);
        unset($data['goods']);

        return app(UpdateBooking::class)($booking, $data, $this->author);
    }

    private function exportData(array $overrides = []): array
    {
        $this->exportContact ??= $this->contactOf($this->client, 3);

        return $this->bookingData([
            'booking' => 'EXP-1',
            'de' => 'Ana',
            'insurance' => null,
            'tipo_fechamento' => 'o',
            'armador_id' => 1,
            'via' => 'Direto',
            'free_time_detention' => 7,
            'data_validade' => '2027-01-31',
            'consolidado' => 'n',
            'porto_origem_id' => $this->destination,
            'porto_destino_id' => $this->origin,
            'contacts' => ['cliente' => [$this->exportContact]],
            ...$overrides,
        ]);
    }

    /** @return list<string> */
    private function policyWarnings(): array
    {
        return $this->sentSubjects()->filter(fn (string $subject) => str_contains($subject, 'Atualização de Apólice'))->values()->all();
    }
}
