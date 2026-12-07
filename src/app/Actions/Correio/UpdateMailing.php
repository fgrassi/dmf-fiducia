<?php

namespace App\Actions\Correio;

use App\Models\ControleCorreio;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * saveSedex (legado), envio existente, e `save` (valor direto na lista): grava os campos e reparte o valor nas despesas das
 * reservas. Com uma delas já numa capa de contabilidade, nada muda.
 *
 * Diferença do legado: a edição do valor na lista não gravava nada nesse caso mas a tela mostrava o valor digitado; aqui recusa
 * com aviso. O número do Sedex, que o legado liberava sempre, fica em {@see ControleCorreio::update()} direto na lista.
 *
 * @throws DomainException
 */
class UpdateMailing
{
    public function __construct(private MailingExpense $expense) {}

    /** @param  array<string, mixed>  $data */
    public function __invoke(ControleCorreio $mailing, array $data): void
    {
        throw_if($this->expense->isInCover($mailing), DomainException::class, 'Registro Não pode ser atualizado: a despesa já está numa capa de contabilidade.');

        DB::transaction(function () use ($mailing, $data) {
            $mailing->update($data);
            $this->expense->share($mailing);
        });
    }
}
