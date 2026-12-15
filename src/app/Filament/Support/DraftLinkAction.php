<?php

namespace App\Filament\Support;

use App\Actions\Booking\Bls\RequestDraftToken;
use App\Models\Embarque;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/** "Solicitar link" do BL online (legado booking/solicitarToken): usado na aba Aprovação BL e no resumo da reserva. */
class DraftLinkAction
{
    /** @param ?Closure(): Embarque $booking sem ele, a reserva é o registro da tela onde a ação está */
    public static function make(string $name, ?Closure $booking = null): Action
    {
        $resolve = fn (?Embarque $record): Embarque => $record ?? $booking();

        return Action::make($name)
            ->label('Solicitar link do BL online')
            ->icon(Heroicon::OutlinedLink)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(fn (?Embarque $record): ?string => ($url = self::currentUrl($resolve($record))) ? "Já existe um link ({$url}). Solicitar de novo renova a validade." : null)
            ->action(function (?Embarque $record) use ($resolve): void {
                try {
                    $token = app(RequestDraftToken::class)($resolve($record));
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Link gerado')->body("{$token['url']} (expira em {$token['expires_at']})")->success()->persistent()->send();
            });
    }

    public static function currentUrl(Embarque $booking): ?string
    {
        return DB::table('bl_online_tokens')->where('booking_id', $booking->getKey())->orderByDesc('created_at')->orderByDesc('id')->value('url');
    }
}
