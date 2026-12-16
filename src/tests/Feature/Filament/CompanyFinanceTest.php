<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\CompanyFinance;
use App\Filament\Resources\Companies\RelationManagers\BillingContactsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\BoletoTermsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\ChargeExceptionRelationManager;
use App\Filament\Resources\Companies\RelationManagers\FiduciaDiscountsRelationManager;
use App\Filament\Resources\Companies\RelationManagers\NegotiatedRatesRelationManager;
use App\Filament\Resources\Companies\RelationManagers\NfseRulesRelationManager;
use App\Models\FiduciaDesconto;
use App\Models\FinClientsBoleto;
use App\Models\FinClientsException;
use App\Models\FinClientsNfseRegra;
use App\Models\FinCompaniesRates;
use App\Models\FinContatoCobranca;
use App\Models\Pessoa;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CompanyFinanceTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('pessoa')->insert([['pessoa_id' => 5, 'nome' => 'Cliente A'], ['pessoa_id' => 6, 'nome' => 'Cliente B']]);
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'US$']);
        DB::table('fin_currencies_rates')->insert(['id' => 3, 'name' => 'Venda', 'ref_currency' => 2]);
    }

    public function test_finance_tab_of_the_company_needs_both_credentials(): void
    {
        $url = CompanyResource::getUrl('finance', ['record' => 5]);

        $this->actingAs($this->user('empresa'))->get($url)->assertForbidden();
        $this->get(CompanyResource::getUrl('edit', ['record' => 5]))->assertDontSee($url);
        $this->actingAs($this->user('financial'))->get($url)->assertForbidden();
        $this->actingAs($this->user('empresa,financial'))->get($url)->assertOk()->assertSee(['Boleto e prazo', 'Exceção de cobrança', 'Contatos de cobrança', 'Desconto Fiducia', 'Taxas', 'NFS-e']);
        $this->get(CompanyResource::getUrl('edit', ['record' => 5]))->assertSee($url);
    }

    /** @return array<string, array{class-string, class-string, string, array<string, mixed>}> */
    public static function cadastros(): array
    {
        return [
            'boleto' => [BoletoTermsRelationManager::class, FinClientsBoleto::class, 'ref_client', ['prazo_imp' => 10]],
            'exceção' => [ChargeExceptionRelationManager::class, FinClientsException::class, 'ref_client', ['justificativa' => 'Recalcula antes']],
            'contato' => [BillingContactsRelationManager::class, FinContatoCobranca::class, 'ref_pessoa', ['email' => 'a@b.com', 'descr' => 'Financeiro']],
            'desconto fiducia' => [FiduciaDiscountsRelationManager::class, FiduciaDesconto::class, 'pessoa_id', ['tipo_desconto' => 'c', 'moeda_id' => 2, 'valor' => 5]],
            'taxa' => [NegotiatedRatesRelationManager::class, FinCompaniesRates::class, 'ref_pessoa', ['ref_currency_rate' => 3, 'tax' => 1.5]],
            'nfs-e' => [NfseRulesRelationManager::class, FinClientsNfseRegra::class, 'ref_client', ['impor_expor' => 'i', 'tomador' => 'bl', 'justificativa' => 'Pedido do cliente']],
        ];
    }

    /**
     * @param  class-string  $manager
     * @param  class-string  $model
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('cadastros')]
    public function test_adds_for_the_open_company_and_lists_only_its_records(string $manager, string $model, string $clientColumn, array $data): void
    {
        $this->actingAs($this->user('empresa,financial'));
        $other = $model::forceCreate([...$data, $clientColumn => 6, ...($model === FinContatoCobranca::class ? ['created_by' => 1, 'created_at' => now()] : [])]);

        $component = $this->manager($manager)
            ->callTableAction(CreateAction::class, data: $data)
            ->assertHasNoTableActionErrors();

        $created = $model::query()->where($clientColumn, 5)->sole();
        $component
            ->assertCanSeeTableRecords([$created])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_editing_the_nfse_rule_keeps_it_on_the_company(): void
    {
        $this->actingAs($this->user('empresa,financial'));
        $rule = FinClientsNfseRegra::forceCreate(['ref_client' => 5, 'impor_expor' => 'i', 'tomador' => 'bl', 'justificativa' => 'antes']);

        $this->manager(NfseRulesRelationManager::class)
            // o campo do cliente vem travado, mas um valor adulterado no navegador não pode levar a regra para outra empresa
            ->callTableAction(EditAction::class, $rule, ['ref_client' => 6, 'justificativa' => 'depois'])
            ->assertHasNoTableActionErrors();

        $this->assertSame([5, 'depois'], [(int) $rule->refresh()->ref_client, $rule->justificativa]);
    }

    public function test_company_already_excepted_or_with_boleto_terms_is_not_added_twice(): void
    {
        $this->actingAs($this->user('empresa,financial'));
        FinClientsException::forceCreate(['ref_client' => 5]);
        FinClientsBoleto::forceCreate(['ref_client' => 5]);

        $this->manager(ChargeExceptionRelationManager::class)
            ->callTableAction(CreateAction::class, data: [])
            ->assertHasTableActionErrors(['ref_client' => 'unique']);

        $this->manager(BoletoTermsRelationManager::class)->assertTableActionHidden(CreateAction::class);
    }

    /** @param  class-string  $manager */
    private function manager(string $manager): Testable
    {
        return Livewire::test($manager, ['ownerRecord' => Pessoa::find(5), 'pageClass' => CompanyFinance::class]);
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
