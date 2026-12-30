<?php

namespace Tests\Unit;

use App\Filament\Support\DecimalInput;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class DecimalInputTest extends TestCase
{
    #[TestWith(['1.234,56', 1234.56])]
    #[TestWith(['5,1234', 5.1234])]
    #[TestWith(['1.500', 1500.0])]
    #[TestWith(['1500.50', 1500.5])]
    #[TestWith(['0.125', 0.125])]
    #[TestWith(['1,234.56', '1,234.56'])]
    #[TestWith(['', null])]
    public function test_reads_brazilian_amounts(string $typed, float|string|null $read): void
    {
        $this->assertSame($read, DecimalInput::parse($typed));
    }
}
