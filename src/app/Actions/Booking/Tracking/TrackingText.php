<?php

namespace App\Actions\Booking\Tracking;

use Illuminate\Support\Str;

/**
 * O texto de uma mensagem de rastreamento (transborda.descr) para exibir ou enviar. As do legado e as geradas pelo sistema (Booking
 * Made, Deadline Update) são gravadas em HTML: passam por limpeza, que tira script e o que mais for perigoso. Texto digitado, sem
 * tags, sai escapado.
 */
class TrackingText
{
    private const TAGS = '#</?(?:br|p|strong|b|em|i|u|font|span|div|table|thead|tbody|tr|td|th|ul|ol|li|a|h[1-6]|hr)(?=[\s/>])[^<>]*>#i';

    public static function isHtml(string $text): bool
    {
        return preg_match(self::TAGS, $text) === 1;
    }

    /** Como no legado, as quebras de linha viram <br> nos dois casos. */
    public static function html(string $text): string
    {
        return nl2br(self::isHtml($text) ? Str::sanitizeHtml($text) : e($text));
    }

    /** Para o cliente que recebe em texto puro. */
    public static function plain(string $text): string
    {
        if (! self::isHtml($text)) {
            return $text;
        }

        $text = preg_replace(['#<br\s*/?>#i', '#</(?:p|tr|li|div|h[1-6])>#i', '#</t[dh]>#i'], ["\n", "\n", ' '], $text);

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
