<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\Relatorios\ValueDispatchPendencies;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class ValueDispatchPendenciesTest extends TestCase
{
    use LegacySchema;

    public function test_only_followup_opens_the_page(): void
    {
        $this->actingAs($this->user('financial'))->get(ValueDispatchPendencies::getUrl())->assertForbidden();
        $this->actingAs($this->user('followup'))->get(ValueDispatchPendencies::getUrl())->assertOk();
    }

    public function test_release_marks_only_the_pending_control_and_needs_lib_val_des(): void
    {
        $this->travelTo('2026-11-16 09:30');
        DB::table('pessoa')->insert(['pessoa_id' => 1, 'nome' => 'Cliente A']);
        DB::table('embarque')->insert([['embarque_id' => 1, 'booking' => 'BKG-1', 'cliente_id' => 1], ['embarque_id' => 2, 'booking' => 'BKG-2', 'cliente_id' => 1]]);
        DB::table('controle_envio_valores')->insert([['embarque_id' => 1, 'status' => 1, 'updated_by' => null, 'updated_at' => null], ['embarque_id' => 2, 'status' => 1, 'updated_by' => null, 'updated_at' => null]]);

        $this->actingAs($this->user('followup'));
        Livewire::test(ValueDispatchPendencies::class)->assertTableActionHidden('liberar', '1');

        $releaser = $this->user('followup', 'lib_val_des');
        $this->actingAs($releaser);
        Livewire::test(ValueDispatchPendencies::class)->callTableAction('liberar', '1');

        $row = DB::table('controle_envio_valores')->where('embarque_id', 1)->first();
        $this->assertSame([2, $releaser->getKey(), '2026-11-16 09:30:00'], [(int) $row->status, (int) $row->updated_by, $row->updated_at]);
        $this->assertSame(1, (int) DB::table('controle_envio_valores')->where('embarque_id', 2)->value('status'));
    }

    private function user(string ...$credentials): User
    {
        return User::find(DB::table('usuario')->insertGetId(['nome' => 'Ana', 'login' => 'ana'.uniqid(), 'senha' => 'x', 'status' => 1, 'credentials' => implode(',', $credentials)]));
    }
}
