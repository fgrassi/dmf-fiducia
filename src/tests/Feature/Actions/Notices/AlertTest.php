<?php

namespace Tests\Feature\Actions\Notices;

use App\Actions\Notices\UpdateNoticeSetting;
use App\Enums\Alert;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class AlertTest extends TestCase
{
    use LegacySchema;

    public function test_without_a_setting_the_alert_goes_to_the_default_recipients_and_copy(): void
    {
        Alert::NfseNotIssued->send('Assunto', '<p>oi</p>');

        $this->assertSame(['Assunto'], $this->sentSubjects()->all());
        $this->assertSame(['financeiro@dmflog.com.br'], $this->sentRecipients());
        $this->assertSame(['chamado@dmflog.com.br'], $this->sentRecipients('cc'));
    }

    public function test_a_disabled_alert_is_not_sent(): void
    {
        app(UpdateNoticeSetting::class)(Alert::ManualSettlement, ['enabled' => false]);

        Alert::ManualSettlement->send('Assunto', '<p>oi</p>');

        $this->assertCount(0, $this->sentSubjects());
    }
}
