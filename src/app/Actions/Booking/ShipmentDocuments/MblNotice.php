<?php

namespace App\Actions\Booking\ShipmentDocuments;

/** Endereço da imagem do cabeçalho dos avisos de MBL (solicitaAprovacaoMbl e mudaStatus do legado). */
class MblNotice
{
    public static function logo(): string
    {
        return rtrim((string) config('services.tracking.url'), '/').'/images/email/head_pront.png';
    }
}
