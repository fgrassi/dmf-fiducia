<?php

namespace App\Actions\Booking\Tracking;

use App\Actions\Booking\ChangeStatus;
use App\Models\Embarque;
use App\Models\Transborda;
use App\Models\User;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * booking/enviaDeadlineUpdate (legado), "Deadline Update" da exportação marítima: grava no rastreamento os deadlines de draft e de
 * carga e o ETD e manda a Cliente, Shipper e ao despachante do cliente, com cópia ao draft e à exportação.
 *
 * Diferenças do legado: sem nenhum dos dois deadlines o envio é recusado e o que falta sai em branco (o legado mandava a data e a
 * hora do clique), sem contato com e-mail válido nada é gravado, e a falha no envio é avisada (o legado respondia sucesso). O PDF
 * sem valores que o código previa não é anexado: no gerenciador a lista de clientes dele vinha vazia.
 */
class SendDeadlineUpdate
{
    /** Frase "*** IMPORTANTE – ATUALIZAÇÃO DE DEADLINES ***", que também vai no assunto. */
    private const PHRASE = 114;

    private const COPIES = ['draft@dmflog.com.br', 'exportacao@dmflog.com.br'];

    public function __construct(private SendTracking $send) {}

    public static function allows(Embarque $booking, User $user): bool
    {
        return $booking->impor_expor === 'e'
            && $booking->tipo_embarque === 'm'
            && $booking->finalizado !== ChangeStatus::CANCELLED
            && (! $user->onlyOperation() || $user->onlyOperation() === 'e');
    }

    public function text(Embarque $booking): string
    {
        $moment = $this->moment(...);

        return '<p>*** IMPORTANTE – ATUALIZAÇÃO DE DEADLINES ***</p>'
            .'<p>Gentileza notar abaixo ATUALIZAÇÃO de deadline para a reserva '.e((string) $booking->booking).'</p>'
            .'<p>Deadline DRAFT: '.$moment($booking->dead_line_draft_armador, 'd-m-Y H:i').'<br>'
            .'Deadline CARGA/LIBERAÇÃO: '.$moment($booking->dead_line_carga_time, 'd-m-Y H:i').'<br>'
            .'ETD: '.$moment($booking->saida_prevista, 'd/m/Y').'</p>'
            .'<p>Lembramos que os deadlines estão sujeitos a alteração sem aviso prévio.</p>'
            ."<p style='background-color: yellow; font-size: 11px;'><strong style='text-decoration: underline; color: red;'>DATAS e DEADLINES:</strong><br>"
            .'Trabalhamos com datas e prazos estimados de acordo com as informações dos armadores.<br>'
            .'Orientamos que despachantes e/ou transportadoras, façam o acompanhamento de datas e deadlines de forma constante junto ao terminal de entrega do(s) container(s) para cumprimento dos prazos e, desta forma, evitar custos adicionais aos exportadores.<br>'
            .'Devido a inúmeras antecipações nos prazos sem prévio aviso dos Armadores, este procedimento é de suma importância para a segurança do embarque.<br>'
            .'Sendo de competência dos Armadores os prazos de dead line, e não tendo a DMF gerência sobre os mesmos, não podemos nos responsabilizar por ajustes que venham a ocorrer. </p>';
    }

    /**
     * getContatosDeadline (legado): Cliente e Shipper da reserva que recebem avisos e os contatos de rastreamento do despachante do
     * cliente nesta operação.
     *
     * @return list<array{nome: ?string, email: ?string, tipo: string}>
     */
    public function contacts(Embarque $booking): array
    {
        $contacts = collect();

        foreach (['embarque_contato_cliente' => 'Cliente', 'embarque_contato' => 'Shipper'] as $table => $type) {
            $contacts = $contacts->concat($this->typed($type, DB::table("{$table} as c")
                ->join('usuario as u', 'u.usuario_id', '=', 'c.usuario_id')
                ->where('c.embarque_id', $booking->getKey())
                ->where('u.receber_avisos', 's')
                ->where('u.status', 1)
                ->orderBy('c.embarque_contato_id'), 'u.nome', 'u.email'));
        }

        if ($booking->despachante_id) {
            $contacts = $contacts->concat($this->typed('Despachante (Cliente)', DB::table('pessoa_contato_despachante as l')
                ->join('despachante_contato as c', 'c.id', '=', 'l.despachante_contato_id')
                ->where('l.pessoa_id', $booking->cliente_id)
                ->where('l.despachante_id', $booking->despachante_id)
                ->where('c.status', 1)
                ->whereIn('l.tipo', ['t', 'a'])
                ->where('c.impor_expor', $booking->impor_expor)
                ->orderBy('c.id'), 'c.name', 'c.email'));
        }

        return $contacts->all();
    }

    /** @return list<string> e-mails que vão receber */
    public function recipients(Embarque $booking): array
    {
        return collect($this->contacts($booking))
            ->map(fn (array $contact) => trim((string) $contact['email']))
            ->filter(fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return bool false se a mensagem foi gravada mas algum envio falhou
     *
     * @throws DomainException
     */
    public function __invoke(Embarque $booking, User $user): bool
    {
        $booking = $booking->fresh();
        throw_unless(self::allows($booking, $user), DomainException::class, 'Esta reserva não envia Deadline Update.');
        throw_if(
            $this->moment($booking->dead_line_draft_armador, 'd') === '' && $this->moment($booking->dead_line_carga_time, 'd') === '',
            DomainException::class,
            'Informe o Dead line Draft ou o Dead line Carga na reserva antes de enviar.',
        );
        throw_if($this->recipients($booking) === [], DomainException::class, 'Nenhum contato com e-mail válido para receber.');

        $tracking = Transborda::create([
            'embarque_id' => $booking->getKey(),
            'descr' => $this->text($booking),
            'data_reg' => today()->toDateString(),
            'ref_frase_transborda' => self::PHRASE,
            'usuario_id' => $user->getKey(),
        ]);

        return ($this->send)($booking, $tracking, $user->getKey(), cc: self::COPIES, recipients: $this->contacts($booking));
    }

    /** '' sem data, inclusive a data zerada do banco antigo. */
    private function moment(?string $value, string $format): string
    {
        return blank($value) || str_starts_with($value, '0000') ? '' : Carbon::parse($value)->format($format);
    }

    /** @return list<array{nome: ?string, email: ?string, tipo: string}> */
    private function typed(string $type, Builder $query, string $name, string $email): array
    {
        return $query->get(["{$name} as nome", "{$email} as email"])
            ->map(fn (object $row) => ['nome' => $row->nome, 'email' => $row->email, 'tipo' => $type])
            ->all();
    }
}
