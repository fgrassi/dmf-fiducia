<?php

namespace App\Actions\Booking;

use App\Actions\Booking\Creation\CreateBooking;
use App\Actions\Booking\Creation\HistorySnapshot;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * common/editCampo (legado): os campos que a tela da reserva marítima editava na própria linha (x-editable), sem abrir a edição.
 * Cada campo grava sozinho; só a mudança vai para o rastreamento e para o histórico de campos, e só quando já havia valor
 * (o primeiro preenchimento não é registrado, como no legado). A aérea não tinha edição na linha.
 *
 * Extras do legado: o CE Mercante grava a data da alteração (editCeMercante), a validade da importação acompanha a cotação
 * (editDataValidadeCotacao), o ETA desejado tem o assunto próprio (editEtaDesejado) e o frete em CC de um BL direto avisa (BookingBlDiretoNotification).
 */
class QuickEditBooking
{
    public const YES_NO = ['s' => 'SIM', 'n' => 'NÃO'];

    public const FREIGHT_PAYMENT = ['p' => 'PP', 'c' => 'CC', 'a' => 'ABROAD'];

    public const AUTHORIZATION = [1 => 'SIM', 2 => 'NÃO'];

    /** Importação marítima (showImp): campo => rótulo. */
    private const IMPORT = [
        'invoice' => 'Invoice',
        'customer_ref' => 'Customer reference',
        'ce_mercante' => 'CE Mercante',
        'data_validade' => 'Validade da cotação',
        'tipo_frete' => 'Local de pagamento do frete',
        'consolidado' => 'Consolidado',
        'vg' => 'VG',
        'chegada_desejada' => 'ETA desejado',
        'data_entrega_agente' => 'Data de entrega ao agente',
        'embarque_obs' => 'Obs. do embarque',
        'data_entrega_container_origem' => 'Entrega do container na origem',
        'via' => 'Via',
        'ctrl_autorizacao_impo' => 'Autorizado',
        'conta_cliente' => 'Conta cliente',
    ];

    /** Exportação marítima (showExpo), sem os prazos (deadlines) da aba de programação. */
    private const EXPORT = [
        'invoice' => 'Invoice',
        'consolidado' => 'Consolidado',
        'tipo_frete' => 'Local de pagamento do frete',
        'conta_cliente' => 'Conta cliente',
        'vg' => 'VG',
        'data_entrega_agente' => 'Data de entrega ao agente',
        'embarque_obs' => 'Obs. do embarque',
        'place_of_receipt' => 'Place of receipt',
        'via' => 'Via',
        'free_time_detention' => 'Free time detention (origem)',
        'free_time' => 'Free time (destino)',
        'obs_free_time_destino' => 'Obs. free time (destino)',
    ];

    /** Obrigatórios na edição completa da exportação marítima (CreateBooking::validate): o lápis não deixa apagar. */
    private const REQUIRED_ON_EXPORT = ['via', 'free_time_detention'];

    private const DATES = ['data_validade', 'chegada_desejada', 'data_entrega_agente', 'data_entrega_container_origem'];

    private const OPTIONS = [
        'consolidado' => self::YES_NO,
        'tipo_frete' => self::FREIGHT_PAYMENT,
        'ctrl_autorizacao_impo' => self::AUTHORIZATION,
    ];

    public function __construct(private BookingLog $log, private CreateBooking $creation, private HistorySnapshot $history) {}

    /** @return array<string, string> campo => rótulo dos campos que a reserva deixa editar na linha */
    public static function fields(Embarque $booking): array
    {
        if ($booking->tipo_embarque !== 'm') {
            return [];
        }

        return match ($booking->impor_expor) {
            'i' => self::IMPORT,
            'e' => self::EXPORT,
            default => [],
        };
    }

    public static function allows(Embarque $booking, User $user): bool
    {
        return self::fields($booking) !== [] && UpdateBooking::allows($booking, $user);
    }

    public static function isDate(string $field): bool
    {
        return in_array($field, self::DATES, true);
    }

    /** @return array<int|string, string>|null */
    public static function options(string $field): ?array
    {
        return self::OPTIONS[$field] ?? null;
    }

    /**
     * @param  array<string, mixed>  $data  campo => valor novo; o que não é campo da reserva é ignorado
     * @return int quantos campos mudaram
     *
     * @throws DomainException
     */
    public function __invoke(Embarque $booking, array $data, User $user): int
    {
        $booking = $booking->fresh();

        throw_unless(self::allows($booking, $user), DomainException::class, 'Esta reserva não pode ser editada.');

        $fields = self::fields($booking);
        $changes = [];

        foreach (array_intersect_key($data, $fields) as $field => $value) {
            $new = self::isDate($field) ? self::day($value) : trim((string) $value);
            $old = self::isDate($field) ? self::day($booking->{$field}) : trim((string) $booking->{$field});

            $new !== $old && $changes[$field] = [$old, $new];
        }

        foreach ($changes as $field => [, $new]) {
            throw_if(
                $booking->impor_expor === 'e' && $new === '' && in_array($field, self::REQUIRED_ON_EXPORT, true),
                DomainException::class,
                "O campo {$fields[$field]} não pode ficar em branco.",
            );
        }

        DB::transaction(function () use ($booking, $fields, $changes, $user) {
            $before = clone $booking;

            foreach ($changes as $field => [$old, $new]) {
                $booking->{$field} = $new === '' ? null : $new;
                $field === 'ce_mercante' && $booking->data_ce_mercante = now()->toDateTimeString();
            }

            $this->history->whenChanged($booking->getKey(), $user->getKey(), fn () => $booking->save());

            foreach ($changes as $field => [$old, $new]) {
                $this->track($booking, $field, $fields[$field], $old, $new, $user->getKey());
            }

            if (isset($changes['data_validade']) && $booking->impor_expor === 'i' && $booking->cotacao_impo_id) {
                DB::table('cotacao_impo')->where('cotacao_impo_id', $booking->cotacao_impo_id)->update(['validade_max' => $booking->data_validade ?: null]);
            }

            if (isset($changes['tipo_frete']) && $this->isDirectBlCollect($booking) && ! $this->isDirectBlCollect($before)) {
                DB::afterCommit(fn () => $this->creation->warnDirectBl($booking));
            }
        });

        return count($changes);
    }

    private function track(Embarque $booking, string $field, string $label, string $old, string $new, int $userId): void
    {
        $this->log->fieldChange('embarque', $field, $booking->getKey(), $old === '' ? null : $old, $new === '' ? null : $new, $userId);

        if ($old === '') {
            return;
        }

        $show = fn (string $value) => match (true) {
            self::isDate($field) && $value !== '' => Carbon::parse($value)->format('d/m/Y'),
            isset(self::OPTIONS[$field]) => self::OPTIONS[$field][$value] ?? $value,
            default => $value,
        };

        $field === 'chegada_desejada'
            ? $this->log->track($booking->getKey(), 'Modificação do ETA Desejado', "O ETA Desejado foi alterado de {$show($old)} para {$show($new)}", $userId)
            : $this->log->track($booking->getKey(), "Atualizado: {$label}", "O Campo {$label} foi alterado de {$show($old)} para {$show($new)}", $userId);
    }

    private function isDirectBlCollect(Embarque $booking): bool
    {
        return $booking->impor_expor === 'e' && (int) $booking->bl_direto === 1 && $booking->tipo_frete === 'c';
    }

    /** A data sem hora; vazio e "0000-00-00" são sem data. */
    private static function day(mixed $value): string
    {
        $day = substr((string) $value, 0, 10);

        return str_starts_with($day, '0000') ? '' : $day;
    }
}
