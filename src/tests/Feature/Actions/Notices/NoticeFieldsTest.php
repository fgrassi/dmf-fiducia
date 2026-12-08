<?php

namespace Tests\Feature\Actions\Notices;

use App\Actions\Notices\NoticeFields;
use App\Enums\Alert;
use App\Enums\Notice;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class NoticeFieldsTest extends TestCase
{
    use LegacySchema;

    public function test_every_default_column_exists_in_the_catalog_and_resolves_a_title(): void
    {
        $withTable = 0;

        foreach ([...Notice::cases(), ...Alert::cases()] as $notice) {
            $catalog = NoticeFields::catalog($notice);

            foreach (NoticeFields::defaults($notice) as [$field]) {
                $this->assertArrayHasKey($field, $catalog, "{$notice->value}: {$field}");
            }

            $columns = NoticeFields::columns($notice);
            $this->assertCount(count(NoticeFields::defaults($notice)), $columns, $notice->value);
            $withTable += (int) ($columns !== []);
        }

        $this->assertGreaterThan(30, $withTable);
    }
}
