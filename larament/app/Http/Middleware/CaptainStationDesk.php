<?php

namespace App\Http\Middleware;

use App\Captain\CaptainStationService;
use App\Http\Controllers\OrderController;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands in for `auth` on `GET /orders` (the cashier screen), and adds
 * «وضع الكابتن» while the vendor flag is on and the device is a captain
 * station.
 *
 * - A captain login ends on any full (not partial-reload) visit to the screen,
 *   so «رجوع», the redirect after completing an order and the browser back
 *   button all return to the locked screen. Partial reloads (live updates,
 *   the poll of the locked screen) never end a session.
 * - With nobody logged in the screen renders locked instead of redirecting to
 *   the login page. Only a station gets this: guests on any other device go
 *   to the login page as before, and no other route is opened to guests.
 */
class CaptainStationDesk
{
    public function __construct(
        private readonly CaptainStationService $stations,
        private readonly Authenticate $authenticate,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->stations->isStation($request)) {
            return $this->authenticate->handle($request, $next);
        }

        if ($request->user() !== null
            && $this->stations->sessionKind($request) === 'captain'
            && ! $this->isPartial($request)) {
            $this->stations->endSession($request);
        }

        if ($request->user() !== null) {
            return $next($request);
        }

        $response = app()->call([app(OrderController::class), 'index']);

        return $response instanceof Responsable ? $response->toResponse($request) : $response;
    }

    private function isPartial(Request $request): bool
    {
        return $request->headers->has('X-Inertia-Partial-Data')
            || $request->headers->has('X-Inertia-Partial-Except');
    }
}
