<?php

namespace App\Actions\Booking\Bls;

use App\Models\Embarque;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * solicitarToken / DraftTokenService (legado): pede à API do draft online (intranet) o link público para o cliente
 * preencher o draft do BL e guarda em bl_online_tokens. Pedir de novo reaproveita a linha da reserva (o link só renova a
 * validade) e zera o registro do e-mail enviado. A empresa do token é o exportador da reserva (pessoa_id_cliente).
 * O legado fixava um e-mail de teste no código; aqui vem de DRAFT_TOKEN_EMAIL (a API exige ao menos um).
 */
class RequestDraftToken
{
    /** @return array{url:string, created_at:string, expires_at:string} @throws DomainException */
    public function __invoke(Embarque $booking): array
    {
        $url = (string) config('services.draft_token.url');
        $companyId = (int) $booking->pessoa_id_cliente;

        if ($url === '') {
            throw new DomainException('API do draft online não configurada (DRAFT_TOKEN_API_URL).');
        }

        if (! $companyId) {
            throw new DomainException('A reserva não tem exportador (cliente) para gerar o link do draft.');
        }

        try {
            $response = Http::acceptJson()->timeout(30)->connectTimeout(3)->post($url, [
                'booking_id' => $booking->getKey(),
                'company_id' => $companyId,
                'emails' => [['email' => config('services.draft_token.email'), 'name' => config('services.draft_token.name')]],
            ]);
        } catch (ConnectionException) {
            throw new DomainException('Não foi possível conectar na API de token.');
        }

        if (! $response->successful()) {
            throw new DomainException($response->json('message') ?: 'Erro ao gerar token na API externa.');
        }

        $data = (array) $response->json('data');
        $publicUrl = (string) ($data['public_url'] ?? '');

        if ($publicUrl === '') {
            throw new DomainException('Token foi gerado, mas a public_url não veio na resposta da API.');
        }

        $token = (string) ($data['token'] ?? $data['key'] ?? basename((string) parse_url($publicUrl, PHP_URL_PATH)));
        $expires = ! empty($data['expires_at']) && strtotime($data['expires_at']) ? strtotime($data['expires_at']) : strtotime('+30 days');
        $now = now()->format('Y-m-d H:i:s');
        $values = ['token' => $token, 'url' => $publicUrl, 'created_at' => $now, 'expires_at' => date('Y-m-d H:i:s', $expires), 'email_enviado_para' => null, 'email_enviado' => null];

        $row = DB::table('bl_online_tokens')->where('booking_id', $booking->getKey())->orderByDesc('created_at')->orderByDesc('id')->first()
            ?? DB::table('bl_online_tokens')->where('token', $token)->first();

        $row
            ? DB::table('bl_online_tokens')->where('id', $row->id)->update($values)
            : DB::table('bl_online_tokens')->insert($values + ['booking_id' => $booking->getKey(), 'company_id' => $companyId, 'created_by' => auth()->id()]);

        return ['url' => $publicUrl, 'created_at' => date('d/m/Y H:i', strtotime($now)), 'expires_at' => date('d/m/Y H:i', $expires)];
    }
}
