<?php

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Models\Contracts\FilamentUser;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Filament's own check answers 403 when a signed-in user can't open the
 * panel. A cashier who reaches /admin from the POS goes back to the cashier
 * screen with a message instead.
 */
class AuthenticateAdminPanel extends Authenticate
{
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();

        if (
            $user instanceof FilamentUser
            && ! $user->canAccessPanel(Filament::getCurrentOrDefaultPanel())
            && AdminAccessDenied::canRedirect($request, $user)
        ) {
            throw new HttpResponseException(AdminAccessDenied::response());
        }

        parent::authenticate($request, $guards);
    }
}
