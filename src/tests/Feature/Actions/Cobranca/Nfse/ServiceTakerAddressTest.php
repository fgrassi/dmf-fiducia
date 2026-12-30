<?php

namespace Tests\Feature\Actions\Cobranca\Nfse;

use App\Actions\Cobranca\Nfse\ServiceTaker;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ServiceTakerAddressTest extends TestCase
{
    use LegacySchema;

    public function test_truncates_typed_district_and_street_instead_of_rejecting_them(): void
    {
        $taker = app(ServiceTaker::class);
        $form = [
            'tipo' => 'pj', 'cpf_cnpj' => '11.222.333/0001-81', 'nome' => 'ACME',
            'endereco_cep' => '90010-000', 'endereco_logradouro' => 'Rua A – '.str_repeat('x', 300), 'endereco_numero' => '12',
            'endereco_bairro' => str_repeat('b', 70), 'endereco_codigo_municipio' => '4314902', 'endereco_uf' => 'rs',
        ];

        $completed = $taker->completeAddress($taker->extract($form));
        $taker->validate($completed);

        $this->assertSame(60, strlen($completed['endereco']['bairro']));
        $this->assertSame(255, strlen($completed['endereco']['logradouro']));
        $this->assertStringStartsWith('Rua A - ', $completed['endereco']['logradouro']);
    }
}
