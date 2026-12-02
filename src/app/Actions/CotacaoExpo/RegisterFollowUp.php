<?php

namespace App\Actions\CotacaoExpo;

use App\Models\CmnClientFup;
use App\Models\CotacaoExpo;
use App\Models\User;
use DomainException;

/** cotacaoExpo/followUp (legado): registra um follow up do cliente sobre a cotação, sem mudar o status dela. */
class RegisterFollowUp
{
    /** @throws DomainException */
    public function __invoke(CotacaoExpo $quotation, string $text, User $user): void
    {
        $text = trim($text);
        throw_if($text === '', DomainException::class, 'O follow up é obrigatório.');

        CmnClientFup::forExportQuotation($quotation, "Follow up cotação {$quotation->referencia}: {$text}", $user);
    }
}
