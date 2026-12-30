<?php

namespace Tests\Feature\Actions\Maintenance;

use App\Actions\Maintenance\MergeRecords;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class MergeRecordsTest extends TestCase
{
    use LegacySchema;

    public function test_companies_are_merged_and_target_is_never_deleted(): void
    {
        [$a, $b] = [DB::table('pessoa')->insertGetId(['nome' => 'ACME']), DB::table('pessoa')->insertGetId(['nome' => 'ACME Ltda'])];
        $booking = DB::table('embarque')->insertGetId(['pessoa_id_cliente' => $b, 'pessoa_id_notify' => $b]);

        $this->assertSame(0, app(MergeRecords::class)('company', [$a], $a));
        app(MergeRecords::class)('company', [$a, $b], $a);

        $this->assertSame($a, (int) DB::table('embarque')->where('embarque_id', $booking)->first()->pessoa_id_cliente);
        $this->assertSame($a, (int) DB::table('embarque')->where('embarque_id', $booking)->first()->pessoa_id_notify);
        $this->assertNull(DB::table('pessoa')->where('pessoa_id', $b)->first());
        $this->assertNotNull(DB::table('pessoa')->where('pessoa_id', $a)->first());
    }
}
