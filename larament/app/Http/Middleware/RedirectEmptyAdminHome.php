<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The panel has no dashboard, so /admin redirects to the first screen in the
 * sidebar. A user who can open the panel but no screen in it has an empty
 * sidebar, and Filament then redirects /admin to /admin forever
 * (ERR_TOO_MANY_REDIRECTS). Stop that here.
 */
class RedirectEmptyAdminHome
{
    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || $request->route()?->getName() !== $panel->generateRouteName('home')) {
            return $next($request);
        }

        $target = $panel->getRedirectUrl(Filament::getTenant());

        if ($target === null || rtrim($target, '/') !== rtrim(url($panel->getPath()), '/')) {
            return $next($request);
        }

        $user = $request->user();

        abort_unless($user !== null && AdminAccessDenied::canRedirect($request, $user), 403);

        return AdminAccessDenied::response();
    }
}
