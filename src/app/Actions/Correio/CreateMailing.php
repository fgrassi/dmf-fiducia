<?php

namespace App\Actions\Correio;

use App\Models\ControleCorreio;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * saveSedex (legado), envio novo: grava o envio e, quando não é formulário, liga as reservas e lança em cada uma a despesa
 * CORREIO com o valor rateado.
 *
 * Diferenças do legado: ele só exigia a reserva no JavaScript da tela; aqui o envio que não é formulário recusa sem reserva.
 * A mesma reserva repetida na lista conta uma vez (o legado criava duas despesas).
 *
 * @throws DomainException
 */
class CreateMailing
{
    public function __construct(private MailingExpense $expense) {}

    /** @param  array{data_envio:string, destinatario:string, estados_id:int, num_sedex:?string, valor:?float, formulario:string, bookings?:array<int|string>}  $data */
    public function __invoke(array $data): ControleCorreio
    {
        $bookings = collect($data['bookings'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $linked = $data['formulario'] === 'n';

        throw_if($linked && $bookings->isEmpty(), DomainException::class, 'Informe pelo menos um embarque.');

        return DB::transaction(function () use ($data, $bookings, $linked) {
            $mailing = ControleCorreio::create([
                'data_envio' => $data['data_envio'],
                'destinatario' => $data['destinatario'],
                'estados_id' => $data['estados_id'],
                'num_sedex' => (string) ($data['num_sedex'] ?? ''),
                'valor' => $data['valor'] ?? null,
                'formulario' => $data['formulario'],
            ]);

            if ($linked) {
                $part = (float) $mailing->valor / $bookings->count();

                foreach ($bookings as $bookingId) {
                    $mailing->bookings()->create(['embarque_id' => $bookingId]);
                    $this->expense->create($bookingId, $part);
                }
            }

            return $mailing;
        });
    }
}
