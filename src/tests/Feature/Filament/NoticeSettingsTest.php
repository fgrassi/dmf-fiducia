<?php

namespace Tests\Feature\Filament;

use App\Actions\Notices\NoticeFields;
use App\Actions\Notices\NoticeTexts;
use App\Enums\Alert;
use App\Enums\Notice;
use App\Enums\Routine;
use App\Filament\Pages\Configuracoes\EditNoticeEmail;
use App\Filament\Pages\Configuracoes\NoticeSettings;
use App\Models\NoticeSetting;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class NoticeSettingsTest extends TestCase
{
    use LegacySchema;

    public function test_edit_changes_recipients_and_copy_of_a_notice(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->assertCanSeeTableRecords([Notice::HapagPending->value])
            ->callAction(TestAction::make('edit')->table(Notice::HapagPending->value), ['enabled' => true, 'time' => '09:30', 'recipients' => ['novo@dmflog.com.br'], 'cc' => ['copia@dmflog.com.br']])
            ->assertHasNoActionErrors();

        $this->assertSame(['novo@dmflog.com.br'], Notice::HapagPending->recipients());
        $this->assertSame(['copia@dmflog.com.br'], Notice::HapagPending->copies());
        $this->assertSame('09:30', Notice::HapagPending->time());
    }

    public function test_email_page_saves_the_text_and_blank_goes_back_to_the_default(): void
    {
        $this->actingAs($this->user('financial'));
        $notice = Notice::OpenCommissions;

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->fillForm(['subject' => 'Comissões de {{data}}', 'body' => '<p>Segue:</p>{{lista}}'])
            ->call('save')
            ->assertHasNoFormErrors();

        $setting = NoticeSetting::firstWhere('notice', $notice->value);
        $this->assertSame('Comissões de {{data}}', $setting->subject);
        $this->assertSame('<p>Segue:</p>{{lista}}', $setting->body);

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->fillForm(['subject' => '', 'body' => null])
            ->call('save');

        $setting->refresh();
        $this->assertNull($setting->subject);
        $this->assertNull($setting->body);
    }

    public function test_email_page_opens_with_the_default_text_and_an_unchanged_text_is_not_saved(): void
    {
        $this->actingAs($this->user('financial'));
        $notice = Notice::OpenCommissions;
        $default = NoticeTexts::for($notice);

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->assertSchemaStateSet(['subject' => $default['subject'], 'body' => $default['body']])
            ->call('save');

        $this->assertNull(NoticeSetting::firstWhere('notice', $notice->value)->subject);
        $this->assertNull(NoticeSetting::firstWhere('notice', $notice->value)->body);
    }

    public function test_email_page_builds_the_list_table_from_the_chosen_fields_and_the_default_is_not_saved(): void
    {
        $this->actingAs($this->user('financial'));
        $notice = Notice::FreeHandPending;

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->assertSchemaStateSet(function (array $state): array {
                $this->assertSame([['field' => 'reserva', 'label' => 'N° Reserva'], ['field' => 'cliente', 'label' => 'Nome Cliente'], ['field' => 'eta', 'label' => '']], array_values($state['columns']));

                return $state;
            })
            ->call('save');

        $this->assertNull(NoticeSetting::firstWhere('notice', $notice->value)->columns);

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->set('data.columns', [['field' => 'armador', 'label' => ''], ['field' => 'master_bl', 'label' => 'MBL']])
            ->call('save');

        $this->assertSame([['field' => 'armador', 'label' => null], ['field' => 'master_bl', 'label' => 'MBL']], NoticeSetting::firstWhere('notice', $notice->value)->columns);
    }

    public function test_email_page_opens_and_saves_the_default_for_every_notice_with_a_table(): void
    {
        $this->actingAs($this->user('financial'));

        foreach (Notice::cases() as $notice) {
            if (NoticeFields::defaults($notice) === []) {
                continue;
            }

            Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])->call('save')->assertHasNoFormErrors();

            $this->assertNull(NoticeSetting::firstWhere('notice', $notice->value)->columns, $notice->value);
        }
    }

    public function test_email_page_opens_and_saves_the_default_for_every_alert(): void
    {
        $this->actingAs($this->user('financial'));

        foreach (Alert::cases() as $alert) {
            Livewire::test(EditNoticeEmail::class, ['notice' => $alert->value])->call('save')->assertHasNoFormErrors();

            $setting = NoticeSetting::firstWhere('notice', $alert->value);
            $this->assertNull($setting->subject, $alert->value);
            $this->assertNull($setting->body, $alert->value);
        }

        Livewire::test(NoticeSettings::class)
            ->set('activeTab', 'alertas')
            ->assertTableActionHasUrl('email', EditNoticeEmail::getUrl(['notice' => Alert::ChargeDeleted->value]), Alert::ChargeDeleted->value);
    }

    public function test_email_page_select_appends_the_variable_to_the_body(): void
    {
        $this->actingAs($this->user('financial'));
        $notice = Notice::OpenCommissions;

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->fillForm(['insert_body_tag' => 'data'])
            ->assertSchemaStateSet(['body' => NoticeTexts::for($notice)['body'].'{{data}}', 'insert_body_tag' => null]);
    }

    public function test_email_page_preview_renders_the_unsaved_text_with_the_chosen_columns(): void
    {
        $this->actingAs($this->user('financial'));

        $page = Livewire::test(EditNoticeEmail::class, ['notice' => Notice::LclPending->value])
            ->fillForm(['subject' => 'Vence {{reserva}}', 'body' => '<p>Texto novo</p>{{lista}}', 'columns' => [['field' => 'etd', 'label' => 'Saída']]]);
        $html = html_entity_decode($page->html());

        $this->assertStringContainsString('Vence BKG123', $html);
        $this->assertStringContainsString('Texto novo', $html);
        $this->assertStringContainsString('<th>Saída</th>', $html);
        $this->assertStringNotContainsString('<th>ETA</th>', $html);
    }

    public function test_restore_default_reloads_the_default_text_and_the_list_links_to_the_email_page(): void
    {
        $this->actingAs($this->user('financial'));
        $notice = Notice::LclPending;

        Livewire::test(EditNoticeEmail::class, ['notice' => $notice->value])
            ->fillForm(['subject' => 'Outro assunto', 'columns' => [['field' => 'etd', 'label' => 'Saída']]])
            ->callAction('restoreDefault')
            ->assertSchemaStateSet(['subject' => NoticeTexts::for($notice)['subject']]);

        Livewire::test(NoticeSettings::class)
            ->assertTableActionHasUrl('email', EditNoticeEmail::getUrl(['notice' => $notice->value]), $notice->value);
    }

    public function test_email_page_is_restricted_and_unknown_notices_are_not_found(): void
    {
        $this->actingAs($this->user('booking'));
        $this->assertFalse(EditNoticeEmail::canAccess());

        $this->actingAs($this->user('financial'));
        $this->get(EditNoticeEmail::getUrl(['notice' => 'nao-existe']))->assertNotFound();
        $this->get(EditNoticeEmail::getUrl(['notice' => Notice::LclPending->value]))->assertOk();
    }

    public function test_edit_changes_the_weekdays_and_requires_at_least_one(): void
    {
        $this->actingAs($this->user('financial'));
        $edit = ['enabled' => true, 'time' => '08:00', 'recipients' => ['a@dmflog.com.br'], 'cc' => []];

        Livewire::test(NoticeSettings::class)
            ->callAction(TestAction::make('edit')->table(Notice::HapagPending->value), [...$edit, 'weekdays' => ['1', '3', '5']])
            ->assertHasNoActionErrors();

        $this->assertSame([1, 3, 5], Notice::HapagPending->weekdays());
        $this->assertSame('Seg, Qua, Sex', Notice::HapagPending->days());

        Livewire::test(NoticeSettings::class)
            ->callAction(TestAction::make('edit')->table(Notice::HapagPending->value), [...$edit, 'weekdays' => []])
            ->assertHasActionErrors(['weekdays']);
    }

    public function test_the_monthly_report_has_a_fixed_day_and_does_not_ask_for_weekdays(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->callAction(TestAction::make('edit')->table(Notice::NotesMonthlyReport->value), ['enabled' => true, 'time' => '09:00', 'recipients' => ['a@dmflog.com.br'], 'cc' => []])
            ->assertHasNoActionErrors();

        $this->assertSame('Dia 1º', Notice::NotesMonthlyReport->days());
        $this->assertSame('09:00', Notice::NotesMonthlyReport->time());
    }

    public function test_search_filters_the_list_by_description_and_recipient(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->searchTable('Hapag')
            ->assertCanSeeTableRecords([Notice::HapagPending->value])
            ->assertCanNotSeeTableRecords([Notice::ExchangeDeadline->value])
            ->searchTable('douglas@dmflog')
            ->assertCanSeeTableRecords([Notice::ExpenseReviewExport->value])
            ->assertCanNotSeeTableRecords([Notice::ExpenseReviewImport->value]);
    }

    public function test_the_list_sorts_by_description_in_both_directions(): void
    {
        $this->actingAs($this->user('financial'));
        $keys = fn (bool $descending): array => collect(Notice::cases())
            ->sortBy(fn (Notice $notice) => mb_strtolower($notice->label()), SORT_NATURAL, $descending)
            ->map->value->values()->all();

        Livewire::test(NoticeSettings::class)
            ->sortTable('label')
            ->assertCanSeeTableRecords($keys(false), inOrder: true)
            ->sortTable('label', 'desc')
            ->assertCanSeeTableRecords($keys(true), inOrder: true);
    }

    public function test_routines_tab_lists_the_generation_crons_and_edits_the_daily_time_and_switch(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->set('activeTab', 'rotinas')
            ->assertCanSeeTableRecords([Routine::GenerateCharges->value, Routine::GenerateCoverSummaries->value])
            ->assertCanNotSeeTableRecords([Notice::HapagPending->value])
            ->callAction(TestAction::make('edit')->table(Routine::GenerateCoverSummaries->value), ['enabled' => false, 'time' => '03:15'])
            ->assertHasNoActionErrors()
            ->callAction(TestAction::make('edit')->table(Routine::GenerateCharges->value), ['enabled' => false])
            ->assertHasNoActionErrors();

        $this->assertFalse(Routine::GenerateCoverSummaries->enabled());
        $this->assertSame('03:15', Routine::GenerateCoverSummaries->time());
        $this->assertFalse(Routine::GenerateCharges->enabled());
        $this->assertNull(Routine::GenerateCharges->time());
    }

    public function test_alerts_tab_edits_the_switch_recipients_and_copy_of_an_alert(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->set('activeTab', 'alertas')
            ->assertCanSeeTableRecords([Alert::ManualSettlement->value])
            ->assertCanNotSeeTableRecords([Notice::HapagPending->value])
            ->callAction(TestAction::make('edit')->table(Alert::ManualSettlement->value), ['enabled' => false, 'recipients' => ['novo@dmflog.com.br'], 'cc' => ['copia@dmflog.com.br']])
            ->assertHasNoActionErrors()
            ->callAction(TestAction::make('edit')->table(Alert::ManualSettlement->value), ['recipients' => []])
            ->assertHasActionErrors(['recipients' => 'required']);

        $this->assertFalse(Alert::ManualSettlement->enabled());
        $this->assertSame(['novo@dmflog.com.br'], Alert::ManualSettlement->recipients());
        $this->assertSame(['copia@dmflog.com.br'], Alert::ManualSettlement->copies());
    }

    public function test_edit_rejects_an_invalid_address_and_an_empty_recipient_list(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->callAction(TestAction::make('edit')->table(Notice::HapagPending->value), ['enabled' => true, 'time' => '09:30', 'recipients' => ['sem-arroba'], 'cc' => []])
            ->assertHasActionErrors(['recipients.0']);

        Livewire::test(NoticeSettings::class)
            ->callAction(TestAction::make('edit')->table(Notice::HapagPending->value), ['enabled' => true, 'time' => '09:30', 'recipients' => [], 'cc' => []])
            ->assertHasActionErrors(['recipients' => 'required']);

        $this->assertSame(0, NoticeSetting::count());
    }

    public function test_notice_with_recipients_from_the_booking_only_edits_the_copy(): void
    {
        $this->actingAs($this->user('financial'));

        Livewire::test(NoticeSettings::class)
            ->callAction(TestAction::make('edit')->table(Notice::MblRelease->value), ['enabled' => false, 'time' => '08:00', 'cc' => ['a@dmflog.com.br']])
            ->assertHasNoActionErrors();

        $setting = NoticeSetting::firstWhere('notice', Notice::MblRelease->value);
        $this->assertFalse($setting->enabled);
        $this->assertNull($setting->recipients);
        $this->assertSame(['a@dmflog.com.br'], $setting->cc);
    }

    public function test_page_is_restricted_to_admin_and_financial(): void
    {
        $this->actingAs($this->user('booking'));
        $this->assertFalse(NoticeSettings::canAccess());

        $this->actingAs($this->user('financial'));
        $this->assertTrue(NoticeSettings::canAccess());
    }

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.$credentials, 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
