<?php

namespace App\Captain;

use App\Auth\BadgeService;
use App\Models\CaptainDevice;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * «وضع الكابتن»: which browsers are captain stations, and what kind of login
 * a station's session holds. Mirrors TerminalDeviceService: marking gives the
 * browser a random token in a long-lived cookie and the server keeps only its
 * hash. While the vendor flag is off nothing here does anything: the cookie
 * is ignored and no session is ever treated as a captain's.
 */
class CaptainStationService
{
    public const COOKIE = 'pos_captain_station';

    /** Session flag of a login made through the badge modal of an action. */
    public const SESSION_CAPTAIN_LOGIN = 'captain_login';

    /** Request attribute memoising the station lookup (null is a valid answer). */
    private const ATTRIBUTE = 'captain.station';

    /** Five years: a station stays marked until a manager removes it. */
    private const COOKIE_MINUTES = 60 * 24 * 365 * 5;

    public function __construct(private readonly FeatureService $features) {}

    public function enabled(): bool
    {
        return $this->features->captainModeEnabled();
    }

    /** The device of this request, only while the vendor flag is on. */
    public function deviceFor(Request $request): ?CaptainDevice
    {
        if (! $this->enabled()) {
            return null;
        }

        if ($request->attributes->has(self::ATTRIBUTE)) {
            $memo = $request->attributes->get(self::ATTRIBUTE);

            return $memo instanceof CaptainDevice ? $memo : null;
        }

        $token = $request->cookie(self::COOKIE);
        $device = is_string($token) && $token !== ''
            ? CaptainDevice::query()->where('token_hash', hash('sha256', $token))->first()
            : null;

        $request->attributes->set(self::ATTRIBUTE, $device ?? false);

        if ($device !== null && ($device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinutes(10)))) {
            $device->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $device;
    }

    public function isStation(Request $request): bool
    {
        return $this->deviceFor($request) !== null;
    }

    /**
     * Mark the browser of this request as a captain station, replacing any
     * earlier mark of the same browser. Returns the cookie to attach.
     */
    public function mark(Request $request, User $by): HttpCookie
    {
        $this->forget($request);

        $token = Str::random(64);

        CaptainDevice::query()->create([
            'name' => Str::limit((string) $request->userAgent(), 180, '') ?: 'جهاز كابتن',
            'token_hash' => hash('sha256', $token),
            'created_by' => $by->getKey(),
            'last_seen_at' => now(),
        ]);

        $request->attributes->remove(self::ATTRIBUTE);

        return Cookie::make(self::COOKIE, $token, self::COOKIE_MINUTES, httpOnly: true, sameSite: 'lax');
    }

    /** Remove the mark of this browser; returns the cookie that clears it. */
    public function unmark(Request $request): HttpCookie
    {
        $this->forget($request);

        return Cookie::forget(self::COOKIE);
    }

    private function forget(Request $request): void
    {
        $token = $request->cookie(self::COOKIE);

        if (is_string($token) && $token !== '') {
            CaptainDevice::query()->where('token_hash', hash('sha256', $token))->delete();
        }

        $request->attributes->remove(self::ATTRIBUTE);
    }

    /**
     * 'captain' (login through an action), 'full' (the «دخول» button or an
     * e-mail login) or null (nobody logged in, or not a station).
     */
    public function sessionKind(Request $request): ?string
    {
        if ($request->user() === null || ! $this->isStation($request)) {
            return null;
        }

        return $request->hasSession() && $request->session()->get(self::SESSION_CAPTAIN_LOGIN) === true
            ? 'captain'
            : 'full';
    }

    /**
     * A badge login on a station never takes the drawer over: the drawer
     * stays with its cashier (spec decision 9).
     */
    public function skipsHandover(Request $request): bool
    {
        return $this->isStation($request)
            && $request->hasSession()
            && $request->session()->get(BadgeService::SESSION_KEY) === true;
    }

    /**
     * Log the user out and drop the whole session. The station cookie is not
     * part of the session and stays.
     */
    public function endSession(Request $request): void
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
