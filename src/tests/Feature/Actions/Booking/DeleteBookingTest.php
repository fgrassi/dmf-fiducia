<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Creation\CreateBooking;
use App\Actions\Booking\DeleteBooking;
use App\Models\Embarque;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BookingCreationFixture;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class DeleteBookingTest extends TestCase
{
    use BookingCreationFixture;
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBookingFixture();
        Storage::fake('tracking_uploads');
    }

    public function test_deletes_the_booking_with_what_belongs_to_it_and_warns_the_department_with_the_justification(): void
    {
        $booking = $this->booking();
        $other = $this->booking(['booking' => 'IMP2-26']);
        $bl = DB::table('bl')->where('embarque_id', $booking->getKey())->value('bl_id');
        $this->row('container', ['bl_id' => $bl]);
        $this->row('cmn_daily_booking_report', ['ref_booking' => $booking->getKey()]);
        $this->file($booking, 'docs_emb/solo.pdf');

        $this->remove($booking, 'Cadastro <duplicado>');

        $this->assertDatabaseMissing('embarque', ['embarque_id' => $booking->getKey()]);

        foreach (['mercadoria', 'bl', 'embarque_contato_cliente'] as $table) {
            $this->assertSame([$other->getKey()], DB::table($table)->pluck('embarque_id')->unique()->map(fn ($id) => (int) $id)->values()->all(), $table);
        }

        $this->assertSame(0, DB::table('rastreamento')->where('ref_embarque', $booking->getKey())->count());
        $this->assertSame([0, 0, 0], [DB::table('container')->count(), DB::table('cmn_daily_booking_report')->count(), DB::table('cmn_files')->count()]);
        Storage::disk('tracking_uploads')->assertMissing('docs_emb/solo.pdf');
        $this->assertSame(['[Aviso] Reserva Excluída - IMP1-26'], $this->sentSubjects()->all());
        $this->assertSame(['importacao@dmflog.com.br'], $this->sentRecipients());
        $this->assertStringContainsString('Cadastro &lt;duplicado&gt;', $this->sentHtml());
    }

    private function booking(array $overrides = []): Embarque
    {
        $booking = app(CreateBooking::class)(
            $this->bookingData(['goods' => [['nome' => 'Peças', 'quantidade' => 1, 'tipo_container_id' => $this->equipment, 'quimico' => 0]], ...$overrides]),
            'i',
            'm',
            $this->author,
        );

        return $booking;
    }

    private function file(Embarque $booking, string $path): int
    {
        Storage::disk('tracking_uploads')->put($path, 'x');
        $file = $this->row('cmn_files', ['name' => basename($path)]);
        $this->row('emb_embarque_files', ['ref_embarque' => $booking->getKey(), 'ref_file' => $file, 'ref_file_type' => 1]);

        return $file;
    }

    private function remove(Embarque $booking, string $justification = 'Erro de cadastro'): void
    {
        app(DeleteBooking::class)($booking, $justification, $this->author);
    }
}
