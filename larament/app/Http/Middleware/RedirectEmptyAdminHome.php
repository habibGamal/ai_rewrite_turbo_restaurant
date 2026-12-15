<?php

namespace App\Http\Middleware;

use App\Filament\Pages\HomePage;
use App\Support\AdminUi;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The panel has no dashboard, so /admin redirects to the first screen in the
 * sidebar. A user who can open the panel but no screen in it has an empty
 * sidebar, and Filament then redirects /admin to /admin forever
 * (ERR_TOO_MANY_REDIRECTS). Stop that here.
 *
 * A user on the new admin UI is sent to «الرئيسية» instead (it is always in
 * their sidebar, so their sidebar is never empty).
 */
class RedirectEmptyAdminHome
{
    public function handle(Request $request, Closure $next): Response
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || $request->route()?->getName() !== $panel->generateRouteName('home')) {
            return $next($request);
        }

        // New admin UI: the panel home is «الرئيسية». The old UI keeps the redirect below.
        if (AdminUi::usesNewUi($request->user())) {
            return redirect(HomePage::getUrl());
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
