<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pedido de freight invoice ao agente de origem (alerta_invoice_agente): um por reserva; o token abre a página de upload. */
class AlertaInvoiceAgente extends Model
{
    protected $table = 'alerta_invoice_agente';

    public $timestamps = false;

    public function embarque(): BelongsTo
    {
        return $this->belongsTo(Embarque::class, 'embarque_id', 'embarque_id');
    }
}
