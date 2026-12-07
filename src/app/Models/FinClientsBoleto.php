<?php

namespace App\Models;

use App\Actions\Cobranca\Recalculation\ChargeRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinClientsBoleto extends Model
{
    protected $table = 'fin_clients_boleto';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $guarded = [];

    /** O cadastro grava as parcelas da importação (parcelas_i) e da exportação (parcelas_e) no JSON boletos_parcelas. */
    protected function parcelasI(): Attribute
    {
        return Attribute::set(fn (array $rows) => $this->storeInstallments('i', $rows));
    }

    protected function parcelasE(): Attribute
    {
        return Attribute::set(fn (array $rows) => $this->storeInstallments('e', $rows));
    }

    /** @return array{boletos_parcelas:?string} sem parcelas nas duas operações, NULL */
    private function storeInstallments(string $operation, array $rows): array
    {
        $map = $this->installmentsMap();
        $map[$operation] = self::normalizeInstallments($rows)['items'];

        return ['boletos_parcelas' => $map['i'] === [] && $map['e'] === [] ? null : json_encode($map)];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Pessoa::class, 'ref_client', 'pessoa_id');
    }

    /** clienteTemBoletoParaEmbarque: o cliente da reserva usa boleto no modal dela (IMPO/EXPO). */
    public static function usesBoleto(Embarque $embarque): bool
    {
        $suffix = ['i' => 'imp', 'e' => 'exp'][$embarque->impor_expor] ?? null;

        return $suffix && (int) self::of($embarque)?->{"boleto_{$suffix}"} === 1;
    }

    /** clienteTemBoletoAutomaticoParaEmbarque: usa boleto no modal e ele sai automaticamente com a IC. */
    public static function usesAutomaticBoleto(Embarque $embarque): bool
    {
        return self::usesBoleto($embarque)
            && (int) self::of($embarque)->{'boleto_automatico_'.($embarque->impor_expor === 'i' ? 'imp' : 'exp')} === 1;
    }

    /** @return array{i: list<array{prazo:int, percentual:float}>, e: list<array{prazo:int, percentual:float}>} getBoletosParcelasMap */
    public function installmentsMap(): array
    {
        $data = json_decode((string) $this->boletos_parcelas, true);

        return [
            'i' => is_array($data['i'] ?? null) ? $data['i'] : [],
            'e' => is_array($data['e'] ?? null) ? $data['e'] : [],
        ];
    }

    /** getParcelasResumo: "7 dias 50% + 14 dias 50%"; menos de duas parcelas não divide o boleto. */
    public function installmentsSummary(string $operation): string
    {
        $items = $this->installmentsMap()[$operation] ?? [];

        return count($items) < 2 ? '' : collect($items)
            ->map(fn (array $item) => (int) $item['prazo'].' dias '.self::formatPercent($item['percentual']).'%')
            ->implode(' + ');
    }

    /**
     * normalizarListaParcelas: linhas em branco somem; vazio é um boleto só; de 2 a 9 linhas, prazo em dias e percentual
     * maiores que zero, somando 100.
     *
     * @param  array<int, array{prazo?:mixed, percentual?:mixed}>  $rows
     * @return array{error:?string, items:list<array{prazo:int, percentual:float}>}
     */
    public static function normalizeInstallments(array $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            $days = trim((string) ($row['prazo'] ?? ''));
            $percent = trim((string) ($row['percentual'] ?? ''));

            if ($days === '' && $percent === '') {
                continue;
            }

            $parsed = self::parsePercent($percent);

            if ((int) $days < 1 || $parsed === null || $parsed <= 0) {
                return ['error' => 'Cada boleto precisa de prazo em dias (maior que zero) e percentual maior que zero.', 'items' => []];
            }

            $items[] = ['prazo' => (int) $days, 'percentual' => $parsed];
        }

        $sum = array_sum(array_column($items, 'percentual'));

        $error = match (true) {
            $items === [] => null,
            count($items) < 2 => 'Para dividir o boleto, informe pelo menos duas linhas. Para um boleto só, deixe a lista vazia e use o prazo negociado.',
            count($items) > 9 => 'É possível cadastrar no máximo 9 boletos por operação.',
            abs($sum - 100) > 0.009 => 'A soma dos percentuais deve ser 100. Soma informada: '.self::formatPercent($sum).'.',
            default => null,
        };

        return $error ? ['error' => $error, 'items' => []] : ['error' => null, 'items' => $items];
    }

    /** parsePercentual: "33,33" ou "33.33". */
    public static function parsePercent(string $value): ?float
    {
        $value = trim($value);

        if (str_contains($value, ',')) {
            $value = str_replace(',', '.', str_replace('.', '', $value));
        }

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    public static function formatPercent(float|int|string $value): string
    {
        $value = round((float) $value, 2);

        return number_format($value, abs($value - round($value)) < 0.001 ? 0 : 2, ',', '.');
    }

    /** listarParcelasParaCobranca: as parcelas da operação da IC; lista vazia é um boleto do valor inteiro. @return list<array{prazo:int, percentual:float}> */
    public static function installmentsFor(FinCharges $charge): array
    {
        $booking = $charge->embarque;

        if (! in_array($booking?->impor_expor, ['i', 'e'], true) || ($clientId = ChargeRates::clientId($booking)) <= 0) {
            return [];
        }

        $items = self::where('ref_client', $clientId)->first()?->installmentsMap()[$booking->impor_expor] ?? [];

        return count($items) < 2 ? [] : $items;
    }

    /** vencimentoPorPrazo: o dia da IC conta como dia 1 do prazo (20 dias = D+19). */
    public static function dueByTerm(FinCharges $charge, int $days): string
    {
        $base = $charge->created_at ? CarbonImmutable::parse($charge->created_at) : CarbonImmutable::now();

        return $base->startOfDay()->addDays(max(0, $days - 1))->toDateString();
    }

    private static function of(Embarque $embarque): ?self
    {
        $client = ChargeRates::clientId($embarque);

        return $client > 0 ? self::where('ref_client', $client)->first() : null;
    }
}
