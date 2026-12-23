<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\QuickEditBooking;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class QuickEditBookingTest extends TestCase
{
    use LegacySchema;

    public function test_saves_only_what_changed_and_logs_the_old_value_in_the_legacy_wording(): void
    {
        $booking = $this->booking(['invoice' => 'INV1', 'via' => 'Santos', 'tipo_frete' => 'p', 'chegada_desejada' => '2026-11-01']);

        $changed = $this->edit($booking, ['invoice' => 'INV2', 'via' => 'Santos', 'tipo_frete' => 'c', 'chegada_desejada' => '2026-11-05', 'customer_ref' => 'REF', 'booking' => 'HACK']);

        $booking->refresh();
        $this->assertSame([4, 'INV2', 'c', 'BKG1'], [$changed, $booking->invoice, $booking->tipo_frete, $booking->booking]);
        $this->assertSame(
            ['Atualizado: Invoice|O Campo Invoice foi alterado de INV1 para INV2', 'Atualizado: Local de pagamento do frete|O Campo Local de pagamento do frete foi alterado de PP para CC', 'Modificação do ETA Desejado|O ETA Desejado foi alterado de 01/11/2026 para 05/11/2026'],
            DB::table('rastreamento')->orderBy('id')->get()->map(fn ($r) => "{$r->assunto}|{$r->historico}")->all(),
            'o primeiro preenchimento (customer_ref) não vai para o rastreamento',
        );
        $this->assertSame(4, DB::table('rastreabilidade_alteracao')->count());
    }

    public function test_ce_mercante_stamps_its_date_and_the_import_validity_follows_the_quotation(): void
    {
        $quotation = DB::table('cotacao_impo')->insertGetId(['pessoa_id' => 1, 'agente_id' => 1, 'armador_id' => 1, 'porto_origem_id' => 1, 'porto_destino_id' => 1, 'transit_time' => 30, 'free_time' => 14, 'incoterm_id' => 1, 'validade_max' => '2026-12-01']);
        $booking = $this->booking(['cotacao_impo_id' => $quotation]);

        $this->edit($booking, ['ce_mercante' => '123', 'data_validade' => '2026-12-20']);

        $this->assertNotNull($booking->fresh()->data_ce_mercante);
        $this->assertSame('2026-12-20', substr((string) DB::table('cotacao_impo')->where('cotacao_impo_id', $quotation)->value('validade_max'), 0, 10));
    }

    public function test_export_does_not_have_the_import_only_fields_and_the_air_booking_is_not_editable(): void
    {
        $export = $this->booking(['impor_expor' => 'e']);
        $air = $this->booking(['tipo_embarque' => 'a']);

        $this->assertSame(0, $this->edit($export, ['ce_mercante' => '1', 'customer_ref' => 'X']));
        $this->assertNull($export->fresh()->ce_mercante);

        $this->expectException(DomainException::class);
        $this->edit($air, ['invoice' => 'X']);
    }

    public function test_the_export_does_not_let_the_required_fields_be_blanked_but_the_import_does(): void
    {
        $export = $this->booking(['impor_expor' => 'e', 'via' => 'Santos']);
        $import = $this->booking(['via' => 'Santos']);

        $this->edit($import, ['via' => '']);
        $this->assertNull($import->fresh()->via);

        $this->expectException(DomainException::class);
        $this->edit($export, ['via' => '']);
    }

    /** @param  array<string, mixed>  $attributes */
    public function test_only_the_voyage_records_the_history_snapshot(): void
    {
        $booking = $this->booking(['vg' => 'V1']);

        $this->edit($booking, ['invoice' => 'INV2']);
        $this->assertSame(0, DB::table('hist_embarque')->count());

        $this->edit($booking->fresh(), ['vg' => 'V2']);
        $this->assertSame(['V2'], DB::table('hist_embarque')->pluck('vg')->all());
    }

    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId($attributes + ['booking' => 'BKG1', 'impor_expor' => 'i', 'tipo_embarque' => 'm']));
    }

    /** @param  array<string, mixed>  $data */
    private function edit(Embarque $booking, array $data): int
    {
        return app(QuickEditBooking::class)($booking, $data, User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana', 'senha' => 'x', 'status' => 1, 'credentials' => 'booking'])));
    }
}
