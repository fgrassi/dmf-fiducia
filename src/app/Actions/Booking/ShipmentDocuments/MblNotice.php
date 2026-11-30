<?php

namespace App\Actions\Booking\ShipmentDocuments;

/** Corpo dos avisos de MBL (solicitaAprovacaoMbl e mudaStatus do legado), com os valores escapados. */
class MblNotice
{
    /** @param  array<string, ?string>  $lines */
    public static function html(string $intro, array $lines): string
    {
        $image = rtrim((string) config('services.tracking.url'), '/').'/images/email/head_pront.png';
        $rows = collect($lines)
            ->map(fn (?string $value, string $label) => "<tr><th style=\"white-space: nowrap\" align=\"left\">{$label}:</th><td>".e((string) $value).'</td></tr>')
            ->implode('');

        return "<img src=\"{$image}\"/><p>{$intro}</p><table>{$rows}</table><hr/>";
    }
}
