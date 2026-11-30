<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>DMF Logistics | Freight invoice</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 40rem; margin: 2rem auto; padding: 0 1rem; color: #222; }
        h1 { color: #c33337; font-size: 1.4rem; }
        th { text-align: left; padding: .25rem 1rem .25rem 0; vertical-align: top; }
        button { background: #c33337; color: #fff; border: 0; border-radius: 4px; padding: .75rem 1.5rem; font-weight: bold; cursor: pointer; }
    </style>
</head>
<body>
    <h1>Freight invoice</h1>

    @if (! $booking)
        <p>This link is not valid. Please contact DMF Logistics at <strong>importacao@dmflog.com.br</strong>.</p>
    @elseif ($received)
        <p>Thank you. The freight invoice for booking <strong>{{ $booking->booking }}</strong> has been received.</p>
        <p>If you need to send another file, please contact <strong>importacao@dmflog.com.br</strong>.</p>
    @else
        <p>Please upload the freight invoice for the shipment below.</p>
        <table>
            @foreach ($details as $label => $value)
                <tr><th>{{ $label }}</th><td>{{ $value }}</td></tr>
            @endforeach
        </table>

        @error('arquivo')
            <p role="alert"><strong>{{ $message }}</strong></p>
        @enderror

        <form method="post" enctype="multipart/form-data" action="{{ route('freight-invoice.store', $token) }}">
            @csrf
            <p>
                <label for="arquivo">Freight invoice file</label><br>
                <input type="file" id="arquivo" name="arquivo" required accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx">
            </p>
            <p>Accepted files: pdf, jpg, jpeg, png, doc, docx, xls, xlsx.</p>
            <p><button type="submit">Upload freight invoice</button></p>
        </form>
    @endif
</body>
</html>
