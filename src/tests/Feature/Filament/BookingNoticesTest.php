<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class BookingNoticesTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
    }

    public function test_shows_the_first_special_instruction_and_removes_it_with_a_justification(): void
    {
        $booking = $this->booking();

        foreach (['Enviar <b> antes', 'Segunda instrução'] as $text) {
            DB::table('instrucao_especial_embarque')->insert(['embarque_id' => $booking, 'instrucao' => $text, 'created_at' => '2026-11-01 10:00:00', 'created_by' => 1]);
        }

        Livewire::test(ViewEmbarque::class, ['record' => $booking])
            ->assertSee('Enviar <b> antes')
            ->assertDontSee('Segunda instrução')
            ->callAction('removerInstrucaoEspecial', ['justificativa' => ''])
            ->assertHasActionErrors(['justificativa' => 'required'])
            ->setActionData(['justificativa' => 'Não vale mais'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(['Segunda instrução'], DB::table('instrucao_especial_embarque')->pluck('instrucao')->all());
        $this->assertDatabaseHas('rastreamento', [
            'ref_embarque' => $booking, 'assunto' => 'Instrução Especial removida', 'evento' => 'd', 'justificativa' => 'Não vale mais',
            'historico' => 'A Instrução Especial "Enviar &lt;b&gt; antes" foi removida.',
        ]);
    }

    public function test_a_booking_without_instruction_or_box_has_no_notice_and_no_removal(): void
    {
        Livewire::test(ViewEmbarque::class, ['record' => $this->booking()])
            ->assertActionHidden('removerInstrucaoEspecial')
            ->assertDontSee('arquivado na caixa')
            ->assertDontSee('Instrução especial');
    }

    public function test_warns_the_boxes_where_the_booking_is_archived_together_with_the_priority(): void
    {
        $booking = $this->booking(['flag_prioritario' => 1]);

        foreach ([[7, 'Expo 2026'], [9, 'Arquivo morto']] as [$id, $name]) {
            DB::table('controle_caixa')->insert(['controle_caixa_id' => $id, 'nome_caixa' => $name]);
            DB::table('controle_caixa_embarque')->insert(['controle_caixa_id' => $id, 'embarque_id' => $booking]);
        }

        Livewire::test(ViewEmbarque::class, ['record' => $booking])
            ->assertSee('Embarque prioritário · O processo está arquivado na caixa: 7 - Expo 2026, 9 - Arquivo morto');
    }

    private function booking(array $columns = []): int
    {
        return DB::table('embarque')->insertGetId(['booking' => 'BKG', 'impor_expor' => 'e', 'tipo_embarque' => 'm', 'cliente_id' => 1, ...$columns]);
    }
}
