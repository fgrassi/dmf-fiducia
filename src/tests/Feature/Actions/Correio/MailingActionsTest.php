<?php

namespace Tests\Feature\Actions\Correio;

use App\Actions\Correio\AddMailingBooking;
use App\Actions\Correio\CreateMailing;
use App\Actions\Correio\DeleteMailing;
use App\Actions\Correio\MailingExpense;
use App\Actions\Correio\RemoveMailingBooking;
use App\Actions\Correio\UpdateMailing;
use App\Models\ControleCorreio;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class MailingActionsTest extends TestCase
{
    use LegacySchema;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('fin_expenses')->insert(['id' => MailingExpense::EXPENSE_ID, 'name' => 'CORREIO', 'ref_currency' => 1]);
    }

    public function test_creates_the_mailing_and_one_expense_per_booking_with_the_split_value(): void
    {
        $mailing = $this->create(['valor' => 100, 'bookings' => [10, 11, '10']]);

        $this->assertSame([10, 11], $mailing->bookings()->pluck('embarque_id')->all());
        $expenses = DB::table('fin_expenses_values')->where('ref_expense', 1082)->orderBy('ref_embarque')->get();
        $this->assertSame([50.0, 50.0], $expenses->pluck('buying_rate')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([10, 10], $expenses->pluck('ref_due_to')->all());
        $this->assertSame([1, 1], $expenses->pluck('ref_currency_br')->all());
    }

    public function test_a_form_mailing_has_no_bookings_or_expenses_and_a_booking_mailing_needs_one(): void
    {
        $this->create(['formulario' => 's', 'valor' => 10]);
        $this->assertSame(0, DB::table('fin_expenses_values')->count());

        $this->expectException(DomainException::class);
        $this->create(['bookings' => []]);
    }

    public function test_updating_the_value_splits_it_again_among_the_expenses(): void
    {
        $mailing = $this->create(['valor' => 100, 'bookings' => [10, 11]]);

        app(UpdateMailing::class)($mailing, ['valor' => 60]);

        $this->assertSame([30.0, 30.0], $this->rates());
    }

    public function test_a_booking_expense_in_a_cover_blocks_update_remove_and_booking_changes(): void
    {
        $mailing = $this->create(['valor' => 100, 'bookings' => [10, 11]]);
        $expenseId = DB::table('fin_expenses_values')->where('ref_embarque', 11)->value('id');
        DB::table('capa_processo_despesa_item')->insert(['capa_processo_id' => 1, 'fin_expenses_values_id' => $expenseId, 'nome' => 'CORREIO', 'valor' => 50]);
        $link = $mailing->bookings()->first();

        foreach ([
            fn () => app(UpdateMailing::class)($mailing, ['valor' => 10]),
            fn () => app(DeleteMailing::class)($mailing),
            fn () => app(AddMailingBooking::class)($mailing, 12),
            fn () => app(RemoveMailingBooking::class)($link),
        ] as $call) {
            try {
                $call();
                $this->fail('Esperava DomainException.');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([50.0, 50.0], $this->rates());
        $this->assertSame(100.0, (float) $mailing->fresh()->valor);
    }

    public function test_adding_and_removing_a_booking_redo_the_split(): void
    {
        $mailing = $this->create(['valor' => 90, 'bookings' => [10, 11]]);

        $link = app(AddMailingBooking::class)($mailing, 12);
        $this->assertSame([30.0, 30.0, 30.0], $this->rates());

        app(RemoveMailingBooking::class)($link);
        $this->assertSame([45.0, 45.0], $this->rates());
        $this->assertSame(0, DB::table('fin_expenses_values')->where('ref_embarque', 12)->count());
    }

    public function test_refuses_a_booking_already_in_the_mailing(): void
    {
        $mailing = $this->create(['bookings' => [10]]);

        $this->expectException(DomainException::class);
        app(AddMailingBooking::class)($mailing, 10);
    }

    public function test_deleting_removes_links_and_only_its_own_expense_of_each_booking(): void
    {
        $other = $this->create(['valor' => 20, 'bookings' => [10]]);
        $mailing = $this->create(['valor' => 100, 'bookings' => [10, 11]]);

        app(DeleteMailing::class)($mailing);

        $this->assertNull(ControleCorreio::find($mailing->getKey()));
        $this->assertSame(0, DB::table('ctr_correio_embarque')->where('controle_correio_id', $mailing->getKey())->count());
        $this->assertSame([10], DB::table('fin_expenses_values')->pluck('ref_embarque')->all());
        $this->assertSame(1, $other->bookings()->count());
    }

    /** @return list<float> */
    private function rates(): array
    {
        return DB::table('fin_expenses_values')->where('ref_expense', 1082)->orderBy('ref_embarque')->pluck('buying_rate')->map(fn ($v) => (float) $v)->all();
    }

    /** @param  array<string, mixed>  $attributes */
    private function create(array $attributes = []): ControleCorreio
    {
        return app(CreateMailing::class)($attributes + ['data_envio' => '2026-12-01', 'destinatario' => 'ACME', 'estados_id' => 4, 'num_sedex' => 'SS1', 'valor' => 10, 'formulario' => 'n']);
    }
}
