<?php

namespace Tests\Feature\Actions\Booking;

use App\Actions\Booking\Favorites;
use App\Actions\Booking\MarkPriority;
use App\Models\Embarque;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\LegacySchema;
use Tests\TestCase;

class FavoritesAndPriorityTest extends TestCase
{
    use LegacySchema;

    public function test_each_user_keeps_their_own_favorites_without_duplicates(): void
    {
        [$ana, $bia, $booking] = [$this->user(1), $this->user(2), $this->booking()];
        $favorites = app(Favorites::class);

        $favorites->add($booking, $ana);
        $favorites->add($booking, $ana);
        $favorites->add($booking, $bia);
        $favorites->remove($booking, $bia);

        $this->assertSame([1], DB::table('embarque_favorito')->pluck('usuario_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([true, false], [$favorites->has($booking, $ana), $favorites->has($booking, $bia)]);
        $this->assertSame([$booking->getKey()], $favorites->listing($ana)->pluck('embarque_id')->all());
        $this->assertSame(0, $favorites->listing($bia)->count());
    }

    public function test_the_fixed_pair_shares_what_one_of_them_adds_but_not_what_one_removes(): void
    {
        [$first, $second, $booking] = [$this->user(140), $this->user(136), $this->booking()];
        $favorites = app(Favorites::class);

        $favorites->add($booking, $first);
        $this->assertTrue($favorites->has($booking, $second));

        $favorites->remove($booking, $second);

        $this->assertSame([true, false], [$favorites->has($booking, $first), $favorites->has($booking, $second)]);
    }

    public function test_the_list_leaves_out_the_bookings_of_the_result_board(): void
    {
        $user = $this->user(1);
        $favorites = app(Favorites::class);
        $favorites->add($this->booking(['flag_resultado' => 1]), $user);
        $favorites->add($shown = $this->booking(['flag_resultado' => null]), $user);

        $this->assertSame([$shown->getKey()], $favorites->listing($user)->pluck('embarque_id')->all());
    }

    public function test_marking_the_priority_records_the_tracking_and_cannot_be_repeated(): void
    {
        [$user, $booking] = [$this->user(1), $this->booking()];

        app(MarkPriority::class)($booking, $user);

        $this->assertSame(1, (int) $booking->fresh()->flag_prioritario);
        $this->assertDatabaseHas('rastreamento', ['ref_embarque' => $booking->getKey(), 'assunto' => 'Definido como prioritário', 'historico' => 'O Embarque foi definido como prioritário']);

        $this->expectException(DomainException::class);

        app(MarkPriority::class)($booking->fresh(), $user);
    }

    #[DataProvider('refused')]
    public function test_only_an_open_import_of_the_user_operation_takes_the_priority(array $columns, string $credentials): void
    {
        $this->assertFalse(MarkPriority::allows($this->booking($columns), $this->user(1, $credentials)));
    }

    public static function refused(): array
    {
        return [
            'exportação' => [['impor_expor' => 'e'], 'booking'],
            'cancelada' => [['finalizado' => 'c'], 'booking'],
            'usuário só de exportação' => [[], 'booking,export'],
        ];
    }

    private function user(int $id, string $credentials = 'booking'): User
    {
        DB::table('usuario')->insert(['usuario_id' => $id, 'nome' => "U{$id}", 'login' => "u{$id}", 'senha' => 'x', 'status' => 1, 'credentials' => $credentials]);

        return User::find($id);
    }

    private function booking(array $columns = []): Embarque
    {
        return Embarque::find(DB::table('embarque')->insertGetId(['booking' => 'BKG', 'impor_expor' => 'i', 'tipo_embarque' => 'm', 'finalizado' => 'n', ...$columns]));
    }
}
