<?php

namespace App\Actions\Booking\Tracking;

use App\Actions\Booking\ChangeStatus;
use App\Models\Embarque;
use App\Models\Transborda;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * booking/enviaBookingMade (legado): "Booking Made" na exportação marítima e "Enviar Programação" na importação marítima. Monta a
 * mensagem com navio, ETD e ETA (e o aviso de carga perigosa), grava no rastreamento e manda aos contatos.
 *
 * Diferenças do legado: sem nenhum contato com e-mail válido nada é gravado (o legado gravava e só então avisava) e os valores vão
 * escapados.
 */
class SendBookingMade
{
    /** Frases do rastreamento que dão o assunto. */
    private const EXPORT_PHRASE = 16;

    private const IMPORT_PHRASE = 27;

    private const MONTHS = ['JANEIRO', 'FEVEREIRO', 'MARÇO', 'ABRIL', 'MAIO', 'JUNHO', 'JULHO', 'AGOSTO', 'SETEMBRO', 'OUTUBRO', 'NOVEMBRO', 'DEZEMBRO'];

    private const DANGEROUS_CARGO = '• Cargas Perigosas não declaradas corretamente estão sujeitas a uma multa de aproximadamente USD 15.000,00 por container. Além da multa, as companhias marítimas se reservam o direito de cobrar todos os custos e consequências relacionadas à violações, multas, danos, incidentes, queixas e ações corretivas do cliente/importador/exportador responsável pelo embarque. Caso a DMF venha a ser cobrada pela falta de declaração, estes custos serão cobrados, juntamente com nossas taxas administrativas.';

    public function __construct(private SendTracking $send, private TrackingRecipients $recipients) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return $booking->tipo_embarque === 'm'
            && in_array($booking->impor_expor, ['i', 'e'], true)
            && $booking->finalizado !== ChangeStatus::CANCELLED
            && (! $user->onlyOperation() || $user->onlyOperation() === $booking->impor_expor);
    }

    /** @return list<string> o que falta informar na reserva (a VG só é exigida na exportação) */
    public function missing(Embarque $booking): array
    {
        return array_keys(array_filter([
            'VG' => $booking->impor_expor === 'e' && blank($booking->vg),
            'Navio' => $this->ship($booking) === '',
            'ETD' => $this->isBlankDate($booking->saida_prevista),
            'ETA' => $this->isBlankDate($booking->chegada_prevista),
            'Porto de Origem' => $this->port($booking->porto_origem_id) === '',
            'Porto de Destino' => $this->port($booking->porto_destino_id) === '',
        ]));
    }

    /** A mensagem em HTML, como o legado a grava no rastreamento. */
    public function text(Embarque $booking): string
    {
        $export = $booking->impor_expor === 'e';
        $ship = e($this->ship($booking));
        $voyage = e((string) $booking->vg);
        $route = 'ETD '.e($this->port($booking->porto_origem_id)).': '.$this->date($booking->saida_prevista, $export)
            .'<br>ETA '.e($this->port($booking->porto_destino_id)).': '.$this->date($booking->chegada_prevista, $export);

        $text = $export
            ? "BOOKING MADE:<br>This is a system automatic confirmation.<br>The shipper will be receiving another e-mail with all your booking details.<br>Vessel: {$ship}<br>VG: {$voyage}<br>{$route}"
            : "BOOKING PROGRAMADO CONFORME SEGUE:<br><br>Navio: {$ship}<br>".($voyage !== '' ? "VG: {$voyage}<br>" : '').$route;

        return $booking->hasChemicalGoods() ? $text.'<br/><br/>'.self::DANGEROUS_CARGO : $text;
    }

    /** @return list<string> e-mails que vão receber */
    public function recipients(Embarque $booking): array
    {
        return collect(($this->recipients)($booking))
            ->map(fn (array $contact) => trim((string) $contact['email']))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return bool false se a mensagem foi gravada mas algum envio falhou
     *
     * @throws DomainException
     */
    public function __invoke(Embarque $booking, User $user): bool
    {
        $booking = $booking->fresh();
        throw_unless(self::allows($booking, $user), DomainException::class, 'Esta reserva não envia Booking Made.');

        $missing = $this->missing($booking);
        throw_if($missing !== [], DomainException::class, 'É necessário informar: '.implode(', ', $missing).'.');
        throw_if($this->recipients($booking) === [], DomainException::class, 'Nenhum contato com e-mail válido para receber.');

        $tracking = Transborda::create([
            'embarque_id' => $booking->getKey(),
            'descr' => $this->text($booking),
            'data_reg' => today()->toDateString(),
            'ref_frase_transborda' => $booking->impor_expor === 'e' ? self::EXPORT_PHRASE : self::IMPORT_PHRASE,
            'usuario_id' => $user->getKey(),
        ]);

        return ($this->send)($booking, $tracking, $user->getKey());
    }

    /** O navio de destino, quando informado, vale mais que o da reserva. */
    private function ship(Embarque $booking): string
    {
        $id = $booking->navio_id_destino ?: $booking->navio_id;

        return $id ? (string) DB::table('navio')->where('navio_id', $id)->value('nome') : '';
    }

    private function port(mixed $id): string
    {
        return $id ? (string) DB::table('porto')->where('porto_id', $id)->value('nome') : '';
    }

    private function isBlankDate(?string $value): bool
    {
        return blank($value) || str_starts_with($value, '0000');
    }

    /** "December/12/2026" na exportação, "12/DEZEMBRO/2026" na importação. */
    private function date(string $value, bool $export): string
    {
        $date = Carbon::parse($value);

        return $export ? $date->format('F/d/Y') : $date->format('d').'/'.self::MONTHS[$date->month - 1].'/'.$date->format('Y');
    }
}
