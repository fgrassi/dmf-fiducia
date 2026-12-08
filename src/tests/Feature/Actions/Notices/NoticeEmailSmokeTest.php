<?php

namespace Tests\Feature\Actions\Notices;

use App\Actions\Notices\NoticeTexts;
use App\Actions\Notices\RenderNoticeEmail;
use App\Enums\Alert;
use App\Enums\Notice;
use Tests\TestCase;

class NoticeEmailSmokeTest extends TestCase
{
    public function test_every_notice_and_alert_renders_its_default_email_with_the_sample_values(): void
    {
        $problems = [];

        foreach ([...Notice::cases(), ...Alert::cases()] as $notice) {
            $samples = array_map(fn (array $tag): string => $tag['sample'], NoticeTexts::for($notice)['tags']);

            [$subject, $html] = app(RenderNoticeEmail::class)->render($notice, null, null, $samples);

            trim($subject) === '' && $problems[] = "{$notice->value}: assunto em branco";

            // a revisão de despesas só tem as duas variáveis condicionais, que no exemplo ficam em branco
            if (! in_array($notice, [Notice::ExpenseReviewImport, Notice::ExpenseReviewExport], true)) {
                trim(strip_tags($html)) === '' && $problems[] = "{$notice->value}: corpo em branco";
            }

            preg_match('/\{\{\w*\}\}/', $subject.$html) && $problems[] = "{$notice->value}: variável sem troca";

            foreach ($this->htmlErrors($html) as $error) {
                $problems[] = "{$notice->value}: HTML mal formado ({$error})";
            }
        }

        $this->assertSame([], $problems);
    }
}
