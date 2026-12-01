<?php

namespace Tests\Feature\Actions\CotacaoImpo;

use App\Actions\CotacaoImpo\GenerateQuotationPdf;
use App\Filament\Resources\CotacoesImpo\Pages\ViewCotacaoImpo;
use App\Models\CotacaoImpo;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\ImportQuotationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class GenerateQuotationPdfTest extends TestCase
{
    use ImportQuotationFixture, LegacySchema;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedQuotationRegisters();
        DB::table('cmn_currencies')->insert([['id' => self::BRL, 'name' => 'Real', 'symbol' => 'R$'], ['id' => self::USD, 'name' => 'Dólar', 'symbol' => 'USD']]);
        $this->user = User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'import']));
        Storage::fake('tracking_uploads');
    }

    public function test_saves_the_file_in_the_tracking_uploads_and_registers_it(): void
    {
        $quotation = $this->quotationWithEquipment();

        $result = app(GenerateQuotationPdf::class)($quotation, $this->user);

        Storage::disk('tracking_uploads')->assertExists('cotacao_impo/cotacao_impo_AB-123-26_20261118120000.pdf');
        $this->assertDatabaseHas('cotacao_impo_arquivo', [
            'cotacao_impo_id' => $quotation->getKey(), 'arquivo' => 'cotacao_impo_AB-123-26_20261118120000.pdf',
            'created_at' => '2026-11-18 12:00:00', 'created_by' => $this->user->getKey(),
        ]);
        $this->assertSame([], $result['changes']);
    }

    public function test_holds_the_pdf_while_the_matrices_bring_changes_and_releases_it_on_the_next_try(): void
    {
        $quotation = $this->quotationWithEquipment();
        $this->carrierMatrix($this->expense('THC'));

        $first = app(GenerateQuotationPdf::class)($quotation, $this->user);

        $this->assertSame([null, ["40' HC" => ['THC']]], [$first['file'], $first['changes']]);
        $this->assertDatabaseCount('cotacao_impo_arquivo', 0);
        $this->assertSame([], Storage::disk('tracking_uploads')->allFiles());
        $this->assertDatabaseHas('cotacao_impo_item', ['cotacao_impo_id' => $quotation->getKey(), 'valor_compra' => 100]);

        $this->assertNotNull(app(GenerateQuotationPdf::class)($quotation, $this->user)['file']);
    }

    public function test_two_matrices_with_different_values_for_the_same_expense_do_not_block_forever(): void
    {
        $quotation = $this->quotationWithEquipment();
        $expense = $this->expense('THC');
        $this->carrierMatrix($expense);
        $this->personMatrix($this->client, $expense, ['valor_compra' => 150]);
        app(GenerateQuotationPdf::class)($quotation, $this->user);

        $second = app(GenerateQuotationPdf::class)($quotation, $this->user);

        $this->assertSame([], $second['changes']);
        $this->assertNotNull($second['file']);
    }

    public function test_the_button_lists_the_expenses_to_review_before_generating(): void
    {
        $this->actingAs($this->user);
        $quotation = $this->quotationWithEquipment();
        $this->carrierMatrix($this->expense('<b>THC</b>'));

        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->callAction('gerarPdf')
            ->assertNotified(Notification::make()
                ->title('Não foi possível gerar o PDF!')
                ->body('Por favor revise as despesas abaixo, pois elas foram importadas/atualizadas a partir da Matriz<br><br><strong>40&#039; HC</strong><br>&lt;b&gt;THC&lt;/b&gt;')
                ->warning()
                ->persistent())
            ->assertRedirect();

        Livewire::test(ViewCotacaoImpo::class, ['record' => $quotation->getKey()])
            ->callAction('gerarPdf')
            ->assertNotified('PDF gerado');

        $this->assertDatabaseCount('cotacao_impo_arquivo', 1);
    }

    private function quotationWithEquipment(): CotacaoImpo
    {
        $quotation = $this->quotation();
        $quotation->update(['referencia' => 'AB/123-26']);
        DB::table('cotacao_impo_container')->insert(['cotacao_impo_id' => $quotation->getKey(), 'tipo_container_id' => $this->equipment, 'quantidade' => 1]);

        return $quotation;
    }
}
