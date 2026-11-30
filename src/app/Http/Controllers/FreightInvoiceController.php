<?php

namespace App\Http\Controllers;

use App\Actions\Booking\FreightInvoice\ReceiveAgentInvoice;
use App\Actions\Notices\BookingTags;
use App\Models\AlertaInvoiceAgente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Página pública (sem login) em que o agente de origem envia a freight invoice; o token do e-mail identifica a reserva. */
class FreightInvoiceController extends Controller
{
    public function show(string $token, BookingTags $tags): Response
    {
        $booking = AlertaInvoiceAgente::query()->where('token', $token)->first()?->embarque;

        $values = $booking ? $tags($booking->getKey()) : [];

        return response()->view('freight-invoice', [
            'booking' => $booking,
            'details' => $booking ? [
                'Booking' => $booking->booking,
                'House BL' => $booking->house_bl,
                'Master BL' => $booking->master_bl,
                'Shipper' => $booking->exportador?->nome,
                'Consignee' => $values['importador'],
                'Port of loading' => $values['porto_origem'],
                'Port of discharge' => $values['porto_destino'],
            ] : [],
            'token' => $token,
            'received' => $booking && ReceiveAgentInvoice::received($booking),
        ], $booking ? 200 : 404);
    }

    public function store(Request $request, string $token, ReceiveAgentInvoice $receive): RedirectResponse
    {
        $booking = AlertaInvoiceAgente::query()->where('token', $token)->first()?->embarque;
        abort_unless((bool) $booking, 404);

        $accepted = 'Accepted files: '.implode(', ', ReceiveAgentInvoice::EXTENSIONS).'.';

        $request->validate(
            ['arquivo' => ['required', 'file', 'extensions:'.implode(',', ReceiveAgentInvoice::EXTENSIONS), 'max:20480']],
            [
                'arquivo.required' => 'Please choose the freight invoice file.',
                'arquivo.uploaded' => 'The file could not be uploaded. Please try again or send a smaller file.',
                'arquivo.file' => 'Please choose a single file.',
                'arquivo.extensions' => $accepted,
                'arquivo.max' => 'The file must not be larger than 20 MB.',
            ],
        );

        $receive($booking, $request->file('arquivo'));

        return redirect()->route('freight-invoice.show', $token);
    }
}
