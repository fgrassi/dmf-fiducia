<?php

namespace Tests\Feature\Actions\PaymentOrders;

use App\Actions\PaymentOrders\AttachPaymentReceipt;
use App\Models\FinPaymentOrder;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AttachPaymentReceiptTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('tracking_uploads');
        $this->travelTo('2026-10-29 10:00');
        DB::table('embarque')->insert([['embarque_id' => 10, 'booking' => 'BKG10'], ['embarque_id' => 11, 'booking' => 'BKG11']]);
        DB::table('cmn_banks')->insert([['id' => 3, 'name' => 'Itaú', 'bank_number' => '341', 'created_by' => 1], ['id' => 4, 'name' => 'Sem número', 'bank_number' => '', 'created_by' => 1]]);
    }

    /** @param  array{ids: list<int>, date: string, bank?: int, file: ?string, message: string}  $case */
    #[DataProvider('invalidRequests')]
    public function test_rejects_an_invalid_request_without_changing_anything(array $case): void
    {
        $order = $this->order(10);
        $canceled = $this->order(10, status: 2);
        $ids = array_map(fn ($key) => match ($key) {
            'open' => $order->getKey(),
            'canceled' => $canceled->getKey(),
            default => 999,
        }, $case['ids']);
        $file = $case['file'] === null ? null : UploadedFile::fake()->create($case['file'], 10);

        try {
            app(AttachPaymentReceipt::class)($ids, $case['date'], $case['bank'] ?? 3, $file, 7);
            $this->fail('A baixa deveria ser recusada.');
        } catch (DomainException $e) {
            $this->assertSame($case['message'], $e->getMessage());
        }

        $this->assertSame([0, 0, 0], [DB::table('cmn_files')->count(), DB::table('emb_embarque_files')->count(), (int) $order->fresh()->status]);
        $this->assertSame([], Storage::disk('tracking_uploads')->allFiles());
    }

    /** @return array<string, array{0: array{ids: list<string>, date: string, file: ?string, message: string}}> */
    public static function invalidRequests(): array
    {
        return [
            'sem ordens' => [['ids' => [], 'date' => '2026-10-27', 'file' => 'a.pdf', 'message' => 'Dados inválidos.']],
            'sem data' => [['ids' => ['open'], 'date' => '', 'file' => 'a.pdf', 'message' => 'Dados inválidos.']],
            'sem arquivo' => [['ids' => ['open'], 'date' => '2026-10-27', 'file' => null, 'message' => 'É necessário anexar o Comprovante de Pagamento.']],
            'extensão' => [['ids' => ['open'], 'date' => '2026-10-27', 'file' => 'a.exe', 'message' => 'Formato de arquivo não permitido. Envie um PDF, JPG ou PNG.']],
            'ordem inexistente' => [['ids' => ['open', 'missing'], 'date' => '2026-10-27', 'file' => 'a.pdf', 'message' => 'Um ou mais pedidos selecionados não foram encontrados.']],
            'banco sem número' => [['ids' => ['open'], 'date' => '2026-10-27', 'bank' => 4, 'file' => 'a.pdf', 'message' => 'Informe o banco pagador.']],
            'ordem cancelada' => [['ids' => ['open', 'canceled'], 'date' => '2026-10-27', 'file' => 'a.pdf', 'message' => 'Não é possível dar baixa em pedidos com Status Pagamento "Cancelada". Revise a seleção.']],
        ];
    }

    private function order(int $booking, int $status = 0): FinPaymentOrder
    {
        return FinPaymentOrder::find(DB::table('fin_payment_orders')->insertGetId(['ref_armador' => 7, 'created_at' => '2026-10-01', 'status' => $status, 'ref_type' => 1, 'ref_embarque' => $booking]));
    }
}
