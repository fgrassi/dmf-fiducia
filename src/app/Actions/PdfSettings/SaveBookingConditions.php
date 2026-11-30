<?php

namespace App\Actions\PdfSettings;

use App\Actions\Booking\Documents\BookingConfirmationPdf;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * configuracaoPdf/update (legado): as condições que saem na Confirmação de Reserva (config_pdf id 1).
 *
 * O mesmo texto é impresso como HTML, sem filtro, pelos PDFs que seguem no legado (seguro, desembaraço e portal do cliente), então
 * a trava é na gravação: só passam as tags de formatação, sem atributo. As quebras de linha são gravadas como as do legado.
 */
class SaveBookingConditions
{
    private const ROW = 1;

    public static function current(): string
    {
        return (string) DB::table('config_pdf')->where('config_pdf_id', self::ROW)->value('observacao');
    }

    /** @return ?string por que o texto não pode ser gravado */
    public static function problem(string $text): ?string
    {
        if (trim($text) === '') {
            return 'O texto das condições não pode ficar em branco.';
        }

        // A coluna é utf8 de 3 bytes: o banco recusa emoji e outros símbolos de 4 bytes.
        if (preg_match('/[\x{10000}-\x{10FFFF}]/u', $text)) {
            return 'Retire emojis e símbolos especiais: o banco não os aceita.';
        }

        $tags = implode('|', BookingConfirmationPdf::MARKUP);
        $rest = preg_replace("#</?(?:{$tags})\\s*/?>#i", '', $text);

        return preg_match('#<[a-z/!?]#i', $rest)
            ? 'Só são aceitas as tags de formatação '.implode(', ', BookingConfirmationPdf::MARKUP).', sem atributos.'
            : null;
    }

    /** @throws DomainException */
    public function __invoke(string $text): void
    {
        $problem = self::problem($text);
        throw_if($problem !== null, DomainException::class, $problem ?? '');

        DB::table('config_pdf')->updateOrInsert(['config_pdf_id' => self::ROW], ['observacao' => preg_replace('/\r\n|\r|\n/', "\r\n", $text)]);
    }
}
