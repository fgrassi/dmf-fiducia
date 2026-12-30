<?php

namespace Tests\Feature\Actions\AccountingCovers;

use App\Actions\AccountingCovers\CreateCoverFolder;
use DomainException;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class CoverFolderActionsTest extends TestCase
{
    use LegacySchema;

    public function test_new_folder_needs_an_open_folder(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Não há caixa aberta');

        app(CreateCoverFolder::class)();
    }
}
