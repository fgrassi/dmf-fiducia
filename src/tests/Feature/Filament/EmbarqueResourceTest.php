<?php

namespace Tests\Feature\Filament;

use App\Actions\Cobranca\Generation\GenerateManualCharge;
use App\Actions\PaymentOrders\Generation\GeneratePaymentOrders;
use App\Actions\PaymentOrders\Other\GenerateOtherPaymentOrders;
use App\Filament\Resources\Embarques\EmbarqueResource;
use App\Filament\Resources\Embarques\Pages\ListEmbarques;
use App\Filament\Resources\Embarques\Pages\ViewEmbarque;
use App\Filament\Resources\Embarques\RelationManagers\ArrivalConfirmationsRelationManager;
use App\Filament\Resources\Embarques\RelationManagers\DepartureConfirmationsRelationManager;
use App\Filament\Resources\Embarques\RelationManagers\ExpensesRelationManager;
use App\Filament\Resources\Embarques\RelationManagers\RemarksRelationManager;
use App\Models\Embarque;
use App\Models\FinExpensesValues;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Resources\RelationManagers\RelationGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class EmbarqueResourceTest extends TestCase
{
    use LegacySchema;

    public function test_forbids_user_without_booking_credential(): void
    {
        $this->actingAs($this->user('financial'))
            ->get(EmbarqueResource::getUrl())
            ->assertForbidden();
    }

    public function test_menu_shows_the_booking_group(): void
    {
        $this->actingAs($this->user('booking'))
            ->get(EmbarqueResource::getUrl())
            ->assertOk()
            ->assertSee('Booking');
    }

    public function test_list_searches_by_cliente_and_filters_by_operation(): void
    {
        $this->actingAs($this->user('booking'));
        $acme = DB::table('pessoa')->insertGetId(['nome' => 'ACME']);
        $other = DB::table('pessoa')->insertGetId(['nome' => 'OUTRA']);
        $import = $this->booking(['booking' => 'IMP1', 'impor_expor' => 'i', 'cliente_id' => $acme]);
        $export = $this->booking(['booking' => 'EXP1', 'impor_expor' => 'e', 'cliente_id' => $other]);

        Livewire::test(ListEmbarques::class)
            ->assertCanSeeTableRecords([$import, $export])
            ->searchTable('ACME')
            ->assertCanSeeTableRecords([$import])
            ->assertCanNotSeeTableRecords([$export])
            ->searchTable('')
            ->filterTable('impor_expor', 'e')
            ->assertCanSeeTableRecords([$export])
            ->assertCanNotSeeTableRecords([$import]);
    }

    public function test_list_tabs_split_by_import_and_export(): void
    {
        $this->actingAs($this->user('booking'));
        $import = $this->booking(['booking' => 'IMP1', 'impor_expor' => 'i']);
        $export = $this->booking(['booking' => 'EXP1', 'impor_expor' => 'e']);

        Livewire::test(ListEmbarques::class)
            ->assertCanSeeTableRecords([$import, $export])
            ->set('activeTab', 'impo')
            ->assertCanSeeTableRecords([$import])
            ->assertCanNotSeeTableRecords([$export])
            ->set('activeTab', 'expo')
            ->assertCanSeeTableRecords([$export])
            ->assertCanNotSeeTableRecords([$import]);
    }

    public function test_view_page_renders_the_booking_details(): void
    {
        $this->actingAs($this->user('booking'));
        $id = DB::table('pessoa')->insertGetId(['nome' => 'ACME']);
        $booking = $this->booking(['booking' => 'IMP1', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => $id, 'finalizado' => 'n']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertSee(['IMP1', 'Importação', 'Marítimo', 'ACME', 'Aberto']);
    }

    public function test_view_page_requests_the_online_bl_link_from_the_summary_and_shows_it(): void
    {
        $this->actingAs($this->user('booking'));
        config(['services.draft_token.url' => 'https://api.test/generate-token']);
        Http::fake(['api.test/*' => Http::response(['data' => ['public_url' => 'https://c.test/draft/xyz', 'token' => 'xyz']])]);
        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'cliente_id' => 1, 'pessoa_id_cliente' => 5]);
        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 1]);

        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSee(['Link BL Online', 'Não solicitado'])
            ->callAction(TestAction::make('solicitarLinkBlOnline')->schemaComponent('link_bl_online_section'))
            ->assertNotified('Link gerado');

        $this->assertSame('https://c.test/draft/xyz', DB::table('bl_online_tokens')->where('booking_id', $export->getKey())->value('url'));
        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])->assertSee('https://c.test/draft/xyz');
        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])->assertDontSee('Link BL Online');
    }

    public function test_view_page_lists_the_goods_with_the_columns_of_each_operation(): void
    {
        $this->actingAs($this->user('booking'));
        $equipment = DB::table('tipo_container')->insertGetId(['nome' => '40HC']);
        $reefer = DB::table('tipo_container')->insertGetId(['tipo_container_id' => 8, 'nome' => '40RF']);
        $goods = fn (Embarque $booking, int $type) => DB::table('mercadoria')->insert([
            'embarque_id' => $booking->getKey(), 'nome' => 'Peças de aço', 'quantidade' => '2', 'tipo_container_id' => $type,
            'gross_weight' => 1234.5, 'net_weight' => 1000, 'carga_perigosa' => 1, 'quimico' => 2, 'super_testado' => 1, 'free_time' => 7, 'temperatura' => -18,
        ]);

        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => 1]);
        $goods($import, $equipment);
        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])
            ->assertSeeInOrder(['Peças de aço', '40HC', 'IMO', 'Sim'])
            ->assertDontSee(['Gross weight', 'Temperatura']);

        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm']);
        $goods($export, $reefer);
        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSee(['40RF', '1.234,5000', 'Super testado?', 'Temperatura', '-18']);

        $air = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'a']);
        $goods($air, $equipment);
        Livewire::test(ViewEmbarque::class, ['record' => $air->getKey()])
            ->assertSee(['Chargeable weight', '1.234,5000'])
            ->assertDontSee(['IMO', 'Free time']);
    }

    public function test_view_page_shows_the_legacy_summary_fields_of_each_operation(): void
    {
        $this->actingAs($this->user('booking'));
        $ship = DB::table('navio')->insertGetId(['nome' => 'MSC Aurora', 'tamanho' => 300]);
        $port = fn (string $name) => DB::table('porto')->insertGetId(['nome' => $name]);
        $coloader = DB::table('armador')->insertGetId(['nome' => 'Coloader X']);
        $office = DB::table('escritorio')->insertGetId(['nome' => 'Office Lisboa', 'nif' => '123', 'observacoes' => 'Rua A']);
        $incoterm = DB::table('incoterm')->insertGetId(['nome' => 'FOB']);
        $author = $this->user('booking', 'criador')->getKey();

        $import = $this->booking([
            'impor_expor' => 'i', 'tipo_embarque' => 'm', 'intIdUser' => $author, 'navio_id' => $ship, 'coloader_id' => $coloader,
            'escritorio_id' => $office, 'incoterm_id' => $incoterm, 'porto_origem_id' => $port('Santos'), 'porto_destino_id' => $port('Lisboa'),
            'saida_prevista' => '2026-11-01', 'chegada_prevista' => '2026-11-11', 'saida_efetiva' => '0000-00-00', 'garantee' => '4',
            'ctr_redestinacao' => 1, 'ctrl_autorizacao_impo' => 2, 'controle_imo' => 's', 'ce_mercante' => 'CE9', 'de' => 'Joana', 'de_fone' => '1199',
            'tipo_frete' => 'c', 'free_time' => 14, 'embarque_obs' => 'Obs do embarque',
        ]);
        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])
            ->assertSee(['Ana', 'MSC Aurora (300 metros)', 'Coloader X', 'Office Lisboa', 'NIF: 123', 'Endereço: Rua A', 'FOB', 'Santos', 'Lisboa', '01/11/2026', '11/11/2026', '45 DAYS', 'Pendente', 'NÃO', 'CE9', 'OK', 'Joana', '1199', 'CC', 'Obs do embarque'])
            ->assertSeeInOrder(['Transit time', '10'])
            ->assertDontSee(['BL direto', 'Fator WM']);

        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'bl_direto' => 1, 'tipo_fechamento' => 'd', 'de' => 'Paulo', 'de_fone' => '5555']);
        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSee(['BL direto', 'SIM', 'Destino / Agente', 'Responsável pelo fechamento', 'Paulo'])
            ->assertDontSee(['5555', 'Security deposit', 'CE Mercante']);

        $air = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'a', 'peso_cotacao' => 100, 'volume_cotacao' => 0.9]);
        Livewire::test(ViewEmbarque::class, ['record' => $air->getKey()])
            ->assertSee(['Peso cotação', 'Fator WM', '150,0000'])
            ->assertDontSee(['Navio', 'Security deposit']);
    }

    public function test_view_page_shows_the_shipment_status_and_the_mbl_consignee_on_maritime_exports_only(): void
    {
        $this->actingAs($this->user('booking'));
        $country = DB::table('paises')->insertGetId(['nome' => 'Chile', 'observacao' => 'Exige carta de crédito']);
        $agent = DB::table('pessoa')->insertGetId(['nome' => 'Agente Sul', 'paises_id' => $country, 'consignar_mbl' => "TO ORDER OF\nBANCO X"]);
        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'pessoa_id_representante' => $agent, 'controle_debit' => '2026-11-02 10:00:00']);

        DB::table('transborda')->insert(['embarque_id' => $export->getKey(), 'ref_frase_transborda' => 16]);
        DB::table('fin_payment_orders')->insert(['ref_embarque' => $export->getKey(), 'ref_armador' => 1, 'ref_type' => 1, 'created_at' => '2026-11-01', 'status' => 0]);

        $this->assertSame([
            'Booking enviado' => true, 'Embarque confirmado' => false, 'Cobrança enviada' => false, 'Pagamento cliente recebido' => false,
            'Recibo enviado' => false, 'Pagamento armador enviado' => false, 'Pré-aviso enviado' => false, 'Debit/Credit note enviado' => true,
            'Chegou no destino' => false,
        ], $export->shipmentStatus());

        DB::table('fin_payment_orders')->update(['status' => 1]);
        $this->assertTrue($export->shipmentStatus()['Pagamento armador enviado']);

        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSee(['Status do embarque', 'Booking enviado', 'Chegou no destino', 'Consignar MBL para', 'TO ORDER OF', 'BANCO X', 'Exige carta de crédito'])
            ->assertDontSee('NRA');

        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', 'pessoa_id_representante' => $agent]);
        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])
            ->assertDontSee(['Status do embarque', 'Consignar MBL para']);
    }

    public function test_shipment_status_adds_the_nra_step_for_aic_exports_to_the_usa(): void
    {
        $usa = DB::table('porto')->insertGetId(['nome' => 'Miami', 'ref_pais' => 4]);
        $booking = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'tipo_fechamento' => 'o', 'bl_direto' => 0, 'pessoa_id_representante' => 1838, 'porto_destino_id' => $usa]);
        $this->assertArrayNotHasKey('NRA', $booking->shipmentStatus());

        DB::table('emb_embarque_files')->insert(['ref_embarque' => $booking->getKey(), 'ref_file_type' => 44, 'ref_file' => 1]);
        $this->assertFalse($booking->shipmentStatus()['NRA']);

        DB::table('embarque_nra')->insert(['embarque_id' => $booking->getKey()]);
        $this->assertTrue($booking->shipmentStatus()['NRA']);
    }

    public function test_export_shipment_shows_the_legacy_export_fields_and_the_negotiated_freights(): void
    {
        $this->actingAs($this->user('booking'));
        $country = DB::table('paises')->insertGetId(['nome' => 'Brasil']);
        $state = DB::table('estados')->insertGetId(['nome' => 'São Paulo', 'paises_id' => $country]);
        $city = DB::table('cidades')->insertGetId(['nome' => 'Santos', 'estados_id' => $state]);
        $final = DB::table('destino_final')->insertGetId(['endereco' => 'Rua do Porto 1', 'zip_code' => '11000', 'pessoa_id' => 1, 'cidade_id' => $city, 'estado_id' => $state, 'pais_id' => $country]);
        DB::table('fin_expenses')->insert(['id' => 703, 'name' => 'Ocean Freight']);

        $export = $this->booking([
            'impor_expor' => 'e', 'tipo_embarque' => 'm', 'place_of_receipt' => 'Santos CY', 'inland' => 2, 'type_of_service' => 'pp',
            'destino_final_id' => $final, 'free_time_detention' => 5, 'free_time' => 14, 'obs_free_time_destino' => 'Contar da descarga',
        ]);
        DB::table('fin_expenses_values')->insert(['ref_embarque' => $export->getKey(), 'ref_expense' => 703, 'billing' => 'c']);

        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSeeInOrder(['Place of receipt', 'Santos CY', 'Porto de embarque', 'Transbordo', 'Porto de descarga', 'Final destination', 'Rua do Porto 1', 'Zip Code: 11000', 'Inland', 'Agente', 'Free time detention (origem)', 'Free time (destino)', 'Obs. free time (destino)', 'Contar da descarga', 'Type of service', 'PORT/PORT'])
            ->assertSee(['Fretes negociados', 'Ocean Freight - CC'])
            ->assertDontSee(['Security deposit', 'Tipo de embarque']);

        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', 'place_of_receipt' => 'Santos CY']);
        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])
            ->assertDontSee(['Place of receipt', 'Fretes negociados', 'Type of service'])
            ->assertSee('Security deposit');
    }

    public function test_view_page_shows_the_parties_of_each_operation_in_the_legacy_order(): void
    {
        $this->actingAs($this->user('booking'));
        $client = DB::table('pessoa')->insertGetId(['nome' => 'CLIENTE SA']);
        $broker = DB::table('despachante')->insertGetId(['nome' => 'DESPACHO LTDA']);
        $dmfBroker = DB::table('despachante')->insertGetId(['nome' => 'DMF BROKER LTDA']);
        $trading = DB::table('trading')->insertGetId(['nome' => 'TRADING SA', 'dtecadastro' => '2026-01-01']);
        $assessoria = DB::table('assessoria')->insertGetId(['nome' => 'ASSESSORIA SA', 'dtecadastro' => '2026-01-01']);
        $notify = DB::table('pessoa')->insertGetId(['nome' => 'NOTIFY SA']);
        $contact = DB::table('despachante_contato')->insertGetId(['ref_despachante' => $broker, 'name' => 'Bia Despachante', 'email' => 'bia@d.com', 'status' => 1, 'impor_expor' => 'i']);
        DB::table('pessoa_contato_despachante')->insert(['pessoa_id' => $client, 'despachante_id' => $broker, 'despachante_contato_id' => $contact]);
        $active = DB::table('usuario')->insertGetId(['nome' => 'Zeca Ativo', 'email' => 'zeca@c.com', 'status' => 1]);
        $inactive = DB::table('usuario')->insertGetId(['nome' => 'Inativo', 'email' => 'off@c.com', 'status' => 0]);

        $import = $this->booking([
            'impor_expor' => 'i', 'tipo_embarque' => 'm', 'cliente_id' => $client, 'pessoa_id_notify' => $notify, 'despachante_id' => $broker,
            'despachante_dmf_id' => $dmfBroker, 'trading_id' => $trading, 'assessoria_id' => $assessoria, 'conta_cliente' => 'Conta 123',
        ]);
        foreach ([$active, $inactive] as $user) {
            DB::table('embarque_contato_cliente')->insert(['embarque_id' => $import->getKey(), 'usuario_id' => $user]);
        }

        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])
            ->assertSeeInOrder(['Dados do cliente', 'CLIENTE SA', 'Zeca Ativo (zeca@c.com)', 'Assessoria', 'ASSESSORIA SA', 'Trading', 'TRADING SA', 'Conta Cliente', 'Conta 123', 'Despachante Cliente', 'DESPACHO LTDA', 'Bia Despachante (bia@d.com)', 'Despachante DMF', 'DMF BROKER LTDA', 'Dados do CNEE', 'Dados do notify', 'NOTIFY SA', 'Dados do shipper'])
            ->assertDontSee('Inativo');

        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'cliente_id' => $client, 'despachante_id' => $broker, 'despachante_dmf_id' => $dmfBroker, 'pessoa_id_notify' => $notify]);
        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSeeInOrder(['Dados do cliente', 'Nenhum contato vinculado', 'Dados do exportador', 'Dados do importador'])
            ->assertDontSee(['Despachante DMF', 'Dados do notify', 'Dados do CNEE']);

        $air = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'a', 'cliente_id' => $client, 'despachante_id' => $broker, 'despachante_dmf_id' => $dmfBroker, 'conta_cliente' => 'Conta 123']);
        Livewire::test(ViewEmbarque::class, ['record' => $air->getKey()])
            ->assertSeeInOrder(['Customer Broker', 'DESPACHO LTDA', 'DMF Broker', 'DMF BROKER LTDA', 'Dados do importador', 'Dados do notify', 'Dados do exportador'])
            ->assertDontSee(['Conta Cliente', 'Despachante Cliente']);
    }

    public function test_view_page_shows_the_general_information_only_on_maritime_exports(): void
    {
        $this->actingAs($this->user('booking'));
        $fields = [
            'dead_line_vgm' => '2026-11-20 14:30:00', 'dead_line_carta_temperatura' => '2026-11-18', 'lista_embarque' => null, 'dead_line_imo' => '2026-11-19 09:00:00',
            'controle_confirmacao' => 1, 'local_retirada' => "Depot A\nDepot B", 'comentarios' => 'Avisar o cliente',
        ];

        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', ...$fields]);
        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertSee(['Informações gerais', '20/11/2026 14:30', '18/11/2026', '19/11/2026 09:00', 'SIM', 'Depot A', 'Avisar o cliente', 'Dead line DDE Liberada', 'N/D']);

        $withList = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'lista_embarque' => 'LISTA 123']);
        Livewire::test(ViewEmbarque::class, ['record' => $withList->getKey()])
            ->assertSee('LISTA 123');

        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', ...$fields]);
        Livewire::test(ViewEmbarque::class, ['record' => $import->getKey()])
            ->assertDontSee('Informações gerais');
    }

    public function test_confirmation_tab_has_a_submenu_for_departure_and_arrival(): void
    {
        $this->actingAs($this->user('booking'));
        $booking = $this->booking(['booking' => 'IMP1']);
        DB::table('departure_confirmation')->insert(['ref_embarque' => $booking->getKey(), 'created_by' => 1, 'created_at' => '2026-11-01 10:00:00']);
        DB::table('frase_transborda')->insert(['id' => 82, 'valor' => 'Embarque', 'categoria_id' => 10]);
        DB::table('transborda')->insert(['embarque_id' => $booking->getKey(), 'ref_frase_transborda' => 82, 'descr' => 'CONFIRMAÇÃO DE EMBARQUE: no navio X', 'data_reg' => '2026-11-01']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->set('activeRelationManager', '2')
            ->assertSee(['Confirmação', 'Confirmação de embarque', 'Confirmação de chegada']);

        Livewire::test(DepartureConfirmationsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertSee(['Confirmado por', 'em 01/11/2026', 'CONFIRMAÇÃO DE EMBARQUE: no navio X']);
        Livewire::test(ArrivalConfirmationsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertSee('Chegada ainda não confirmada');
    }

    public function test_expenses_list_the_reservation_expenses_with_unit_bl_container_and_formatted_values(): void
    {
        $booking = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm']);
        $unit = DB::table('fin_expenses_unities')->insertGetId(['name' => 'Container', 'acronym' => 'CNTR']);
        $thc = DB::table('fin_expenses')->insertGetId(['name' => 'THC', 'ref_unity' => $unit]);
        $usd = DB::table('cmn_currencies')->insertGetId(['name' => 'Dólar', 'symbol' => 'USD']);
        $bl = DB::table('bl')->insertGetId(['embarque_id' => $booking->getKey(), 'bl' => 'HBL1']);
        $container = DB::table('container')->insertGetId(['bl_id' => $bl, 'numero' => 'MSKU1234567']);
        $expense = $this->expense($booking, ['ref_expense' => $thc, 'ref_bl' => $bl, 'ref_container' => $container, 'buying_rate' => 1234.5, 'ref_currency_br' => $usd, 'billing' => 'p']);
        $other = $this->expense($this->booking(['booking' => 'OUTRA']), ['ref_expense' => $thc]);

        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertCanSeeTableRecords([$expense])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnStateSet('despesa.label', 'THC / CNTR', $expense)
            ->assertTableColumnStateSet('bl.bl', 'HBL1', $expense)
            ->assertTableColumnStateSet('container_number', 'MSKU1234567', $expense)
            ->assertTableColumnStateSet('buying_rate', 'USD 1.234,50', $expense)
            ->assertTableColumnFormattedStateSet('billing', 'PP', $expense);
    }

    public function test_expenses_show_exw_only_on_exports_and_sales_percentage_only_on_air(): void
    {
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm']), 'pageClass' => ViewEmbarque::class])
            ->assertTableColumnVisible('flag_exw')
            ->assertTableColumnHidden('selling_rate_perc');

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'a']), 'pageClass' => ViewEmbarque::class])
            ->assertTableColumnHidden('flag_exw')
            ->assertTableColumnVisible('selling_rate_perc');
    }

    public function test_creates_edits_and_deletes_an_expense_from_the_tab(): void
    {
        $this->travelTo('2026-10-29 10:00');
        $booking = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm']);
        DB::table('fin_expenses')->insert(['id' => 500, 'name' => 'Documentação']);
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('fin_expenses_values_due_to')->insert(['id' => 7, 'name' => 'DMF']);
        $user = $this->user('booking');
        $this->actingAs($user);
        $component = Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class]);

        $component
            ->callAction(TestAction::make(CreateAction::class)->table(), ['ref_expense' => 500, 'billing' => 'p', 'ref_due_to' => 7, 'ref_currency_br' => 2, 'buying_rate' => 100, 'ref_currency_sr' => 2, 'selling_rate' => 150])
            ->assertHasNoFormErrors();

        $expense = FinExpensesValues::sole();
        $this->assertSame([$booking->getKey(), 100.0, 150.0, $user->getKey()], [$expense->ref_embarque, $expense->buying_rate, $expense->selling_rate, $expense->created_by]);

        $component
            ->callAction(TestAction::make(EditAction::class)->table($expense), ['ref_expense' => 500, 'billing' => 'p', 'ref_due_to' => 7, 'ref_currency_br' => 2, 'buying_rate' => 120, 'ref_currency_sr' => 2, 'selling_rate' => 150])
            ->assertHasNoFormErrors();
        $this->assertSame(120.0, $expense->fresh()->buying_rate);

        $component->callAction(TestAction::make(DeleteAction::class)->table($expense));
        $this->assertModelMissing($expense);
    }

    public function test_shows_the_legacy_message_and_does_not_save_when_the_rule_is_broken(): void
    {
        $booking = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm']);
        DB::table('fin_expenses')->insert(['id' => 1, 'name' => 'Ocean Freight']);
        DB::table('cmn_currencies')->insert([['id' => 1, 'name' => 'Real', 'symbol' => 'R$'], ['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']]);
        DB::table('fin_expenses_values_due_to')->insert(['id' => 7, 'name' => 'DMF']);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), ['ref_expense' => 1, 'billing' => 'p', 'ref_due_to' => 7, 'ref_currency_br' => 1, 'buying_rate' => 100, 'ref_currency_sr' => 2, 'selling_rate' => 150])
            ->assertNotified('O Frete Internacional não pode ser lançado em R$!');

        $this->assertSame(0, FinExpensesValues::count());
    }

    public function test_an_expense_in_a_charge_cannot_be_deleted_or_have_its_sale_changed_from_the_tab(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['ref_expense' => 500, 'buying_rate' => 80, 'ref_currency_br' => 2]);
        DB::table('fin_charges_items')->insert(['ref_charge' => 1, 'ref_expense' => $expense->getKey(), 'ref_currency' => 1, 'created_at' => '2026-10-01']);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertActionDisabled(TestAction::make(DeleteAction::class)->table($expense))
            ->assertActionDisabled(TestAction::make('venderCusto')->table($expense))
            ->assertActionEnabled(TestAction::make(EditAction::class)->table($expense));

        $this->assertModelExists($expense);
    }

    public function test_the_edit_form_disables_only_the_fields_the_financial_link_locks(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['ref_expense' => 500]);
        DB::table('ordem_pagamento_item')->insert(['ordem_pagamento_id' => 1, 'ref_expense' => $expense->getKey(), 'ref_currency' => 1, 'created_at' => '2026-10-01']);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->mountAction(TestAction::make(EditAction::class)->table($expense))
            ->assertFormFieldDisabled('buying_rate')
            ->assertFormFieldDisabled('ref_expense')
            ->assertFormFieldEnabled('selling_rate');
    }

    public function test_an_expense_in_a_payment_order_and_a_credit_note_has_nothing_to_edit(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['ref_expense' => 500]);
        DB::table('ordem_pagamento_item')->insert(['ordem_pagamento_id' => 1, 'ref_expense' => $expense->getKey(), 'ref_currency' => 1, 'created_at' => '2026-10-01']);
        DB::table('fin_credit_note_items')->insert(['ref_credit_note' => 1, 'ref_expense' => $expense->getKey()]);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertActionDisabled(TestAction::make(EditAction::class)->table($expense));
    }

    public function test_the_finance_releases_and_revokes_the_edit_of_the_marked_expenses_from_the_tab(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['ref_expense' => 500]);
        DB::table('fin_charges_items')->insert(['ref_charge' => 1, 'ref_expense' => $expense->getKey(), 'ref_currency' => 1, 'created_at' => '2026-10-01']);
        DB::table('fin_charges')->insert(['id' => 1, 'ref_type' => 1, 'ref_booking' => $booking->getKey(), 'status' => 0, 'created_at' => '2026-10-01']);

        $this->actingAs($this->user('booking'));
        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertActionHidden(TestAction::make('liberarEdicao')->table()->bulk());

        $this->actingAs($this->user('financial,booking'));
        $component = Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->selectTableRecords([$expense->getKey()])
            ->callAction(TestAction::make('liberarEdicao')->table()->bulk(), ['justificativa' => 'curta'])
            ->assertHasActionErrors(['justificativa']);

        $component = Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->selectTableRecords([$expense->getKey()])
            ->callAction(TestAction::make('liberarEdicao')->table()->bulk(), ['justificativa' => 'Venda lançada errada pelo comercial'])
            ->assertNotified('1 despesa(s) liberada(s) para edição. Após o ajuste, recalcule a Instrução de Cobrança.');

        $this->assertSame(1, (int) $expense->fresh()->edicao_liberada);

        $component
            ->selectTableRecords([$expense->getKey()])
            ->callAction(TestAction::make('revogarLiberacao')->table()->bulk())
            ->assertNotified('1 liberação(ões) de edição revogada(s).');

        $this->assertSame(0, (int) $expense->fresh()->edicao_liberada);
    }

    public function test_manual_charge_is_generated_for_the_marked_expenses_only(): void
    {
        $booking = $this->booking();
        $first = $this->expense($booking, ['buying_rate' => 1]);
        $second = $this->expense($booking, ['buying_rate' => 2]);
        $this->expense($booking, ['buying_rate' => 3]);
        $user = $this->user('financial,booking');
        $this->actingAs($user);
        $this->mock(GenerateManualCharge::class)
            ->shouldReceive('__invoke')
            ->once()
            ->withArgs(fn (Embarque $b, ?array $ids, User $u) => $b->is($booking) && $ids === [$first->getKey(), $second->getKey()] && $u->is($user))
            ->andReturn(1);

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->selectTableRecords([$first->getKey(), $second->getKey()])
            ->callAction(TestAction::make('gerarCobrancaManual')->table()->bulk())
            ->assertNotified('1 cobrança gerada com sucesso!');
    }

    public function test_manual_charge_without_marked_expenses_uses_all_pending_and_reports_when_none_is_created(): void
    {
        $booking = $this->booking();
        $this->actingAs($this->user('manager,booking'));
        $this->mock(GenerateManualCharge::class)
            ->shouldReceive('__invoke')
            ->once()
            ->withArgs(fn (Embarque $b, ?array $ids) => $ids === null)
            ->andReturn(0);

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->callAction(TestAction::make('gerarCobrancaTodas')->table())
            ->assertNotified('Nenhuma cobrança gerada!');
    }

    public function test_manual_charge_is_hidden_from_users_without_manager_or_financial_credential(): void
    {
        $booking = $this->booking();
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertActionHidden(TestAction::make('gerarCobrancaTodas')->table())
            ->assertActionHidden(TestAction::make('gerarCobrancaManual')->table()->bulk());
    }

    public function test_review_button_marks_the_import_booking_and_is_hidden_on_exports(): void
    {
        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', 'revisao_despesas' => 'n']);
        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm']);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $import, 'pageClass' => ViewEmbarque::class])
            ->callAction(TestAction::make('revisao')->table())
            ->assertNotified('Despesas revisadas.');
        $this->assertSame('s', $import->fresh()->revisao_despesas);

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $export, 'pageClass' => ViewEmbarque::class])
            ->assertActionHidden(TestAction::make('revisao')->table());
    }

    public function test_review_button_shows_the_due_to_message_when_an_expense_lacks_it(): void
    {
        $import = $this->booking(['impor_expor' => 'i', 'tipo_embarque' => 'm', 'revisao_despesas' => 'n']);
        $this->expense($import, ['ref_due_to' => null]);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $import, 'pageClass' => ViewEmbarque::class])
            ->callAction(TestAction::make('revisao')->table())
            ->assertNotified('Todas as despesas necessitam estar com o campo "Due To" informado!');

        $this->assertSame('n', $import->fresh()->revisao_despesas);
    }

    public function test_sell_cost_button_equalizes_the_selling_to_the_cost_after_confirmation(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['buying_rate' => 40, 'ref_currency_br' => 2, 'selling_rate' => 90, 'ref_currency_sr' => 1]);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->callAction(TestAction::make('venderCusto')->table($expense))
            ->assertNotified('Venda igualada ao custo.');

        $this->assertSame([40.0, 2], [$expense->fresh()->selling_rate, $expense->fresh()->ref_currency_sr]);
    }

    public function test_row_shows_who_created_and_updated_and_warns_about_a_thin_margin(): void
    {
        $booking = $this->booking();
        $creator = DB::table('usuario')->insertGetId(['nome' => 'Bia', 'login' => 'bia', 'senha' => 'x', 'status' => 1]);
        $updater = DB::table('usuario')->insertGetId(['nome' => 'Caio', 'login' => 'caio', 'senha' => 'x', 'status' => 1]);
        $thin = $this->expense($booking, ['buying_rate' => 100, 'selling_rate' => 150, 'ref_currency_br' => 2, 'ref_currency_sr' => 2, 'created_by' => $creator, 'created_at' => '2026-10-01', 'updated_by' => $updater, 'updated_at' => '2026-10-02']);
        $wide = $this->expense($booking, ['buying_rate' => 100, 'selling_rate' => 300, 'ref_currency_br' => 2, 'ref_currency_sr' => 2]);
        $otherCurrency = $this->expense($booking, ['buying_rate' => 100, 'selling_rate' => 101, 'ref_currency_br' => 2, 'ref_currency_sr' => 1]);
        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertTableColumnStateSet('low_margin', 'warning', $thin)
            ->assertTableColumnStateSet('low_margin', null, $wide)
            ->assertTableColumnStateSet('low_margin', null, $otherCurrency)
            ->assertSee('Criado por Bia em 01/10/2026')
            ->assertSee('Atualizado por Caio em 02/10/2026');
    }

    public function test_view_page_downloads_the_pdfs_and_reports_a_missing_quotation(): void
    {
        $this->actingAs($this->user('booking'));
        DB::table('cmn_currencies')->insert(['id' => 2, 'name' => 'Dólar', 'symbol' => 'USD']);
        DB::table('fin_expenses')->insert(['id' => 500, 'name' => 'Doc', 'ref_unity' => 1]);
        $booking = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'booking' => 'EXP1']);
        DB::table('bl')->insert(['embarque_id' => $booking->getKey(), 'bl' => '1001']);
        $this->expense($booking, ['ref_expense' => 500, 'buying_rate' => 10, 'selling_rate' => 10, 'ref_currency_br' => 2, 'ref_currency_sr' => 2, 'billing' => 'p']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('instrucaoCobranca')
            ->assertFileDownloaded('billing_EXP1.pdf')
            ->callAction('valoresCompra')
            ->assertFileDownloaded('EXP1.pdf')
            ->callAction('valoresDespesa')
            ->assertNotified('Não há cotação para a moeda USD');
    }

    public function test_payment_order_is_generated_from_the_marked_expenses_and_reports_the_ignored_ones(): void
    {
        $booking = $this->booking();
        $first = $this->expense($booking, ['buying_rate' => 1]);
        $second = $this->expense($booking, ['buying_rate' => 2]);
        $this->actingAs($this->user('financial,booking'));
        $this->mock(GeneratePaymentOrders::class)
            ->shouldReceive('fromSelection')
            ->once()
            ->withArgs(fn (Embarque $b, array $ids) => $b->is($booking) && $ids === [$first->getKey(), $second->getKey()])
            ->andReturn(['success' => true, 'message' => '1 ordem(ns) de pagamento gerada(s) com sucesso!', 'orders' => [9], 'ignored' => [['id' => $second->getKey(), 'reason' => 'Despesa já lançada em ordem de pagamento.']]]);

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->selectTableRecords([$first->getKey(), $second->getKey()])
            ->callAction(TestAction::make('gerarOrdemPagamento')->table()->bulk())
            ->assertNotified('1 ordem(ns) de pagamento gerada(s) com sucesso!');
    }

    public function test_payment_order_generation_shows_the_error_and_is_hidden_without_the_financial_credential(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['buying_rate' => 1]);
        $this->actingAs($this->user('financial,booking'));
        $this->mock(GeneratePaymentOrders::class)->shouldReceive('fromSelection')->once()->andThrow(new \DomainException('Cadastre o armador para pagamento da reserva.'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->selectTableRecords([$expense->getKey()])
            ->callAction(TestAction::make('gerarOrdemPagamento')->table()->bulk())
            ->assertNotified('Cadastre o armador para pagamento da reserva.');

        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertActionHidden(TestAction::make('gerarOrdemPagamento')->table()->bulk());
    }

    public function test_other_payment_order_is_generated_from_the_marked_expenses_by_a_financial_user_only(): void
    {
        $booking = $this->booking();
        $expense = $this->expense($booking, ['buying_rate' => 1]);
        $this->actingAs($this->user('financial,booking'));
        $this->mock(GenerateOtherPaymentOrders::class)
            ->shouldReceive('fromSelection')
            ->once()
            ->withArgs(fn (Embarque $b, array $ids) => $b->is($booking) && $ids === [$expense->getKey()])
            ->andReturn(['success' => true, 'message' => '1 ordem(ns) de pagamento gerada(s) com sucesso!', 'orders' => [9], 'ignored' => []]);

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->selectTableRecords([$expense->getKey()])
            ->callAction(TestAction::make('gerarOrdemPagamentoOutros')->table()->bulk())
            ->assertNotified('1 ordem(ns) de pagamento gerada(s) com sucesso!');

        $this->actingAs($this->user('booking'));

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->assertActionHidden(TestAction::make('gerarOrdemPagamentoOutros')->table()->bulk());
    }

    public function test_header_actions_follow_the_status_of_the_booking(): void
    {
        $this->actingAs($this->user('booking'));
        $export = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'finalizado' => 'n']);
        $suspended = $this->booking(['impor_expor' => 'e', 'tipo_embarque' => 'm', 'finalizado' => 'p']);
        $cancelled = $this->booking(['finalizado' => 'c']);

        Livewire::test(ViewEmbarque::class, ['record' => $export->getKey()])
            ->assertActionVisible('suspender')
            ->assertActionVisible('cancelar')
            ->assertActionHidden('reativar');
        Livewire::test(ViewEmbarque::class, ['record' => $suspended->getKey()])->assertActionVisible('reativar');
        Livewire::test(ViewEmbarque::class, ['record' => $cancelled->getKey()])
            ->assertActionHidden('cancelar')
            ->assertActionHidden('atualizarEtd');
    }

    public function test_cancelling_requires_a_justification_and_updates_the_booking(): void
    {
        $this->actingAs($this->user('booking'));
        $booking = $this->booking(['finalizado' => 'n']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('cancelar', ['justificativa' => ''])
            ->assertHasActionErrors(['justificativa' => 'required']);
        $this->assertSame('n', $booking->fresh()->finalizado);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('cancelar', ['justificativa' => 'Cliente desistiu'])
            ->assertHasNoActionErrors();

        $this->assertSame('c', $booking->fresh()->finalizado);
        $this->assertSame('Cliente desistiu', DB::table('rastreamento')->value('historico'));
    }

    public function test_updates_the_etd_and_hides_the_action_after_the_departure_confirmation(): void
    {
        $this->actingAs($this->user('booking'));
        $booking = $this->booking(['saida_prevista' => '2026-11-01', 'chegada_prevista' => '2026-11-21']);

        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->callAction('atualizarEtd', ['etd' => '2026-11-05']);

        $this->assertSame('2026-11-25', substr($booking->fresh()->chegada_prevista, 0, 10));

        DB::table('departure_confirmation')->insert(['ref_embarque' => $booking->getKey(), 'created_by' => 7]);
        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])->assertActionHidden('atualizarEtd');
    }

    public function test_release_action_needs_a_pending_release_and_the_lib_emb_credential(): void
    {
        $booking = $this->booking();
        DB::table('liberacao_embarque')->insert(['embarque_id' => $booking->getKey(), 'status' => 0]);

        $this->actingAs($this->user('booking'));
        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])->assertActionHidden('liberarEmbarque');

        $this->actingAs($this->user('booking,lib_emb', 'rel'));
        Livewire::test(ViewEmbarque::class, ['record' => $booking->getKey()])
            ->assertActionVisible('liberarEmbarque')
            ->callAction('liberarEmbarque')
            ->assertActionHidden('liberarEmbarque');
        $this->assertSame(1, (int) DB::table('liberacao_embarque')->value('status'));
    }

    public function test_remarks_tab_adds_and_removes_remarks_and_saves_the_booking_notes(): void
    {
        $user = $this->user('booking');
        $this->actingAs($user);
        $booking = $this->booking();

        $component = Livewire::test(RemarksRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewEmbarque::class])
            ->callAction(TestAction::make(CreateAction::class)->table(), ['mensagem' => 'Ligar amanhã'])
            ->assertHasNoActionErrors()
            ->assertSee('Ligar amanhã')
            ->callAction(TestAction::make('bookingNotes')->table(), ['embarque_obs' => 'Carga frágil']);

        $this->assertSame('Carga frágil', $booking->fresh()->embarque_obs);
        $this->assertSame('2', RemarksRelationManager::getBadge($booking->fresh(), ViewEmbarque::class));

        $remark = $booking->remarks()->first();
        $component->callAction(TestAction::make(DeleteAction::class)->table($remark));
        $this->assertSame(0, $booking->remarks()->count());
    }

    public function test_history_group_tab_shows_the_remarks_badge(): void
    {
        $this->actingAs($this->user('booking'));
        $booking = $this->booking(['embarque_obs' => 'Carga frágil']);

        $group = collect(EmbarqueResource::getRelations())->first(fn ($relation) => $relation instanceof RelationGroup && $relation->getLabel() === 'Histórico');
        $group->ownerRecord($booking)->pageClass(ViewEmbarque::class);

        $this->assertSame('1', $group->getBadge());
    }

    /** @param  array<string, mixed>  $attributes */
    private function booking(array $attributes = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId($attributes + ['booking' => 'BKG'.random_int(1000, 9999), 'tipo_embarque' => 'm', 'cliente_id' => 1]));
    }

    /** @param  array<string, mixed>  $attributes */
    private function expense(Embarque $booking, array $attributes): FinExpensesValues
    {
        return FinExpensesValues::find(DB::table('fin_expenses_values')->insertGetId($attributes + ['ref_embarque' => $booking->getKey()]));
    }

    private function user(string $credentials, string $login = 'ana'): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => $login, 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
