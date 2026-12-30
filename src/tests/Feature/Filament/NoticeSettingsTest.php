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

    private function user(string $credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.$credentials, 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]));
    }
}
