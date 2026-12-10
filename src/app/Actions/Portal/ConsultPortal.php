<?php

namespace App\Actions\Portal;

use App\Models\Embarque;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * booking/consultarIntegracaoPortal (legado): consulta o Portal Integrador (DCSA Track & Trace) pelo SCAC do armador e grava os eventos.
 * Pede também o callback do webhook, para os eventos seguintes chegarem sem nova consulta.
 */
class ConsultPortal
{
    public function __construct(private PortalReferences $references, private PortalEvents $events) {}

    /**
     * @return array{count: int} eventos novos
     *
     * @throws DomainException mensagem pronta para o usuário
     */
    public function __invoke(Embarque $booking): array
    {
        $errors = $this->references->validate($booking);

        if ($errors) {
            throw new DomainException(implode(' ', $errors));
        }

        $scac = strtoupper(trim((string) $booking->armador->scac));
        $queries = $this->references->queries($booking);

        if ($queries === []) {
            throw new DomainException('Não foi possível montar a consulta ao Portal Integrador para esta reserva.');
        }

        $all = [];

        foreach ($queries as $references) {
            foreach ($this->fetch($scac, $references) as $event) {
                if (is_array($event)) {
                    $all[! empty($event['eventID']) ? (string) $event['eventID'] : md5(json_encode($event))] ??= $event;
                }
            }
        }

        $this->events->markConsulted($booking);

        return ['count' => $this->events->upsert($booking->getKey(), array_values($all))];
    }

    /**
     * @param  array<string, string>  $references
     * @return list<mixed>
     */
    private function fetch(string $scac, array $references): array
    {
        $config = config('services.integrator');

        if (! $config['url'] || ! $config['client_id'] || ! $config['client_secret']) {
            throw new DomainException('Configuração do Portal Integrador incompleta (INTEGRATOR_API_URL, INTEGRATOR_CLIENT_ID e INTEGRATOR_CLIENT_SECRET).');
        }

        $headers = ['Accept' => 'application/json', 'X-Client-Id' => $config['client_id'], 'X-Client-Secret' => $config['client_secret']];
        $webhookUrl = $config['webhook_url'] ?: rtrim((string) config('app.url'), '/').'/api/integracao/webhook';

        if ($webhookUrl && $config['webhook_secret']) {
            $headers += ['X-Webhook-Url' => $webhookUrl, 'X-Webhook-Secret' => $config['webhook_secret']];
        }

        try {
            $response = Http::withHeaders($headers)->timeout(60)->connectTimeout(10)
                ->get(rtrim($config['url'], '/').'/api/v2/events', ['carrierCode' => $scac, 'force' => '1'] + $references);
        } catch (ConnectionException $e) {
            throw new DomainException(self::friendly($e->getMessage(), $scac, 0).' (HTTP 0)');
        }

        if (! $response->successful()) {
            $message = self::errorMessage($response->json(), 'Falha ao consultar o Portal Integrador.');

            throw new DomainException(self::friendly($message, $scac, $response->status()).' (HTTP '.$response->status().')');
        }

        return (array) $response->json();
    }

    /** extractIntegratorErrorMessage */
    public static function errorMessage(mixed $body, string $fallback): string
    {
        if (! is_array($body)) {
            return $fallback;
        }

        if (isset($body['errors'][0]['message'])) {
            return (string) $body['errors'][0]['message'];
        }

        if (! empty($body['message']) && is_string($body['message'])) {
            return $body['message'];
        }

        $messages = collect($body['errors'] ?? [])->flatMap(fn ($errors) => is_array($errors) ? array_map('strval', array_filter($errors, 'is_scalar')) : (is_string($errors) ? [$errors] : []));

        return $messages->isNotEmpty() ? $messages->implode(' ') : $fallback;
    }

    /** formatIntegratorErrorMessage: troca as mensagens técnicas do integrador por orientação. */
    public static function friendly(string $message, string $scac, int $status): string
    {
        $message = trim($message);

        return match (true) {
            str_contains(strtolower($message), 'app\\models\\carrier'), str_contains(strtolower($message), 'is inactive in the integrator') => "Armador {$scac} não está ativo no Portal Integrador. Ative o armador no painel do integrador.",
            $status === 404 && str_contains(strtolower($message), 'not configured') => "Armador {$scac} não está cadastrado no Portal Integrador.",
            str_contains(strtolower($message), 'carrierbookingreference e equipmentreference') => 'HMM exige Booking e Nº do container juntos na consulta.',
            default => $message !== '' ? $message : 'Falha ao consultar o Portal Integrador.',
        };
    }
}
