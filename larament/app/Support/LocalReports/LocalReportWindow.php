<?php

namespace App\Support\LocalReports;

use App\Enums\OptionalFeature;
use App\Models\Shift;
use App\Services\FeatureService;
use App\Terminals\UserTerminalLock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Throwable;

/**
 * God-mode «قصر التقارير على الشهر الحالي داخل الشبكة المحلية».
 *
 * When the feature is on, a request that did not come through the shop's
 * public Cloudflare address (localturbo.system, a LAN IP, anything else)
 * sees report data from the start of the current month only. Filters are
 * clamped silently: no notice, no error, the date fields simply hold dates
 * inside the month.
 *
 * Requests through the tunnel are recognised by a raw Host equal to the
 * public APP_URL / APP_EXTERNAL_URL host, or by Cloudflare's
 * CF-Connecting-IP header arriving from the loopback peer (cloudflared on
 * the server). Anything else is restricted. Console and queue code without
 * an HTTP request is never restricted.
 */
final class LocalReportWindow
{
    private const REQUEST_ATTRIBUTE = 'local_report_window.restricted';

    /** Filter keys that hold the first day of a period. */
    private const START_KEYS = ['startDate', 'from', 'created_from'];

    /** Filter keys that hold the last day of a period. */
    private const END_KEYS = ['endDate', 'to', 'created_until'];

    /** Report filters whose value is one shift id. */
    private const SHIFT_KEYS = ['shift_id'];

    /** Report filters whose value is a list of shift ids. */
    private const SHIFT_LIST_KEYS = ['shifts'];

    /** Comparison selects that would reach before the window. */
    private const COMPARE_KEYS = ['compareTo'];

    public static function isRestricted(): bool
    {
        // Artisan and queue workers have no visitor; exports already carry
        // the query built during the web request.
        if (! app()->bound('request') || (app()->runningInConsole() && ! app()->runningUnitTests())) {
            return false;
        }

        $request = request();

        if ($request->attributes->has(self::REQUEST_ATTRIBUTE)) {
            return (bool) $request->attributes->get(self::REQUEST_ATTRIBUTE);
        }

        $restricted = self::featureEnabled() && ! self::cameThroughPublicUrl($request);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $restricted);

        return $restricted;
    }

    /** Forget the cached decision (tests switch the feature mid-request). */
    public static function flush(): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove(self::REQUEST_ATTRIBUTE);
        }
    }

    /**
     * Fails closed: only a request that proves it came through the tunnel
     * is public. Uses the raw Host header and the raw TCP peer, never the
     * X-Forwarded-* values (TRUSTED_PROXIES=* would let a LAN browser fake
     * them).
     */
    public static function cameThroughPublicUrl(Request $request): bool
    {
        $rawHost = strtolower((string) preg_replace('/:\d+$/', '', (string) $request->server('HTTP_HOST', '')));

        if ($rawHost !== '' && in_array($rawHost, self::publicHosts(), true)) {
            return true;
        }

        // cloudflared on the shop server itself: Cloudflare's header arriving
        // from this machine (loopback, or the server's own LAN address when
        // the tunnel points at http://<server-ip>). The same header from
        // another LAN device is ignored.
        return filled($request->headers->get('CF-Connecting-IP')) && self::peerIsThisServer($request);
    }

    public static function peerIsThisServer(Request $request): bool
    {
        $peer = (string) $request->server('REMOTE_ADDR', '');

        if ($peer === '') {
            return false;
        }

        if (in_array($peer, ['127.0.0.1', '::1'], true) || str_starts_with($peer, '127.')) {
            return true;
        }

        $serverAddr = (string) $request->server('SERVER_ADDR', '');

        return $serverAddr !== '' && $peer === $serverAddr;
    }

    /**
     * What the check saw on this request, for the vendor console.
     *
     * @return array{public: bool, host: string, peer: string, server: string, cloudflare: bool, public_hosts: list<string>}
     */
    public static function describe(Request $request): array
    {
        return [
            'public' => self::cameThroughPublicUrl($request),
            'host' => (string) $request->server('HTTP_HOST', ''),
            'peer' => (string) $request->server('REMOTE_ADDR', ''),
            'server' => (string) $request->server('SERVER_ADDR', ''),
            'cloudflare' => filled($request->headers->get('CF-Connecting-IP')),
            'public_hosts' => self::publicHosts(),
        ];
    }

    /**
     * Hosts of APP_URL / APP_EXTERNAL_URL / LOCAL_REPORTS_PUBLIC_HOSTS that
     * are real public domains.
     *
     * @return list<string>
     */
    public static function publicHosts(): array
    {
        $hosts = [];

        $extra = array_map(
            fn (string $host): string => str_contains($host, '://') ? $host : 'https://'.$host,
            array_filter(array_map('trim', explode(',', (string) config('app.local_reports_public_hosts', '')))),
        );

        foreach ([config('app.url'), config('app.external_url'), ...$extra] as $url) {
            $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));

            if ($host === '' || self::isLocalHost($host)) {
                continue;
            }

            $hosts[] = $host;
        }

        return array_values(array_unique($hosts));
    }

    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        if ($host === 'localhost' || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)) {
            return true;
        }

        foreach (['.system', '.local', '.localhost', '.lan', '.internal', '.home', '.test'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /** First moment the restricted viewer may see. */
    public static function start(): CarbonImmutable
    {
        return CarbonImmutable::now()->startOfMonth();
    }

    /**
     * Clamp a report's filters to the window. Returns the array unchanged
     * when the request is not restricted.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array<string, mixed>|null
     */
    public static function clampFilters(?array $filters): ?array
    {
        if ($filters === null || ! self::isRestricted()) {
            return $filters;
        }

        $min = self::start()->toDateString();

        foreach ([...self::START_KEYS, ...self::END_KEYS] as $key) {
            if (array_key_exists($key, $filters) && filled($filters[$key])) {
                $filters[$key] = self::clampDate($filters[$key], $min);
            }
        }

        foreach (self::SHIFT_LIST_KEYS as $key) {
            if (array_key_exists($key, $filters) && is_array($filters[$key])) {
                $filters[$key] = self::allowedShiftIds($filters[$key]);
            }
        }

        foreach (self::SHIFT_KEYS as $key) {
            if (array_key_exists($key, $filters) && filled($filters[$key])) {
                $filters[$key] = self::allowedShiftIds([$filters[$key]]) === [] ? null : $filters[$key];
            }
        }

        foreach (self::COMPARE_KEYS as $key) {
            if (array_key_exists($key, $filters)) {
                $filters[$key] = 'none';
            }
        }

        // Empty choices mean "everything" to the report services: no shifts
        // picked = every shift ever, no dates = all time. Fill them instead:
        // the latest shift of the window, or the 1st..today.
        if (($filters['filterType'] ?? null) === 'shifts') {
            if (blank($filters['shifts'] ?? null)) {
                $filters['shifts'] = self::defaultShiftIds();
            }
        } elseif (array_key_exists('presetPeriod', $filters) || array_key_exists('filterType', $filters)) {
            if (blank($filters['startDate'] ?? null)) {
                $filters['startDate'] = $min;
            }
            if (blank($filters['endDate'] ?? null)) {
                $filters['endDate'] = CarbonImmutable::now()->toDateString();
            }
        }

        return $filters;
    }

    /**
     * The shift picked when «شفتات محددة» is chosen with no shift: the
     * latest shift that started inside the window (on the user's sales
     * point when they are locked to one), as the select's string value.
     * Never empty: an empty list means "all shifts" to the reports, so a
     * month without shifts yields ['0'], which matches nothing.
     *
     * @return list<string>
     */
    public static function defaultShiftIds(): array
    {
        return [self::latestShiftId(true) ?? '0'];
    }

    /**
     * The latest shift the user may report on (their sales point when locked
     * to one), as the shift select's string value. $insideWindow limits it
     * to shifts that started this month.
     */
    public static function latestShiftId(bool $insideWindow): ?string
    {
        $lockedTerminalId = UserTerminalLock::forUser();

        $id = Shift::query()
            ->when($insideWindow, fn ($query) => $query->where('start_at', '>=', self::start()))
            ->when(
                $lockedTerminalId !== null,
                fn ($query) => $query->whereHas('terminalSessions', fn ($sessions) => $sessions->where('terminal_id', $lockedTerminalId)),
            )
            ->orderByDesc('start_at')
            ->orderByDesc('id')
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    /** Clamp one date value; the original type (string) is kept. */
    public static function clampDate(mixed $value, ?string $min = null): mixed
    {
        if (! self::isRestricted() || blank($value) || ! is_string($value)) {
            return $value;
        }

        $min ??= self::start()->toDateString();

        try {
            $date = CarbonImmutable::parse($value);
        } catch (Throwable) {
            return $min;
        }

        return $date->toDateString() < $min ? $min : $value;
    }

    /**
     * Keep only the shifts that started inside the window.
     *
     * @param  array<int|string, mixed>  $shiftIds
     * @return list<mixed>
     */
    public static function allowedShiftIds(array $shiftIds): array
    {
        $shiftIds = array_values(array_filter($shiftIds, fn ($id): bool => filled($id)));

        if ($shiftIds === [] || ! self::isRestricted()) {
            return $shiftIds;
        }

        $allowed = Shift::query()
            ->whereIn('id', array_map('intval', $shiftIds))
            ->where('start_at', '>=', self::start())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_filter($shiftIds, fn ($id): bool => in_array((int) $id, $allowed, true)));
    }

    /**
     * Limit a query to rows on or after the window's start.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function scope(Builder $query, string $column = 'created_at'): Builder
    {
        if (self::isRestricted()) {
            $query->where($column, '>=', self::start());
        }

        return $query;
    }

    /** Minimum date for report date pickers (null = no limit). */
    public static function minDate(): ?string
    {
        return self::isRestricted() ? self::start()->toDateString() : null;
    }

    /**
     * Drop period presets that lie wholly before the window.
     *
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    public static function presetOptions(array $options): array
    {
        if (! self::isRestricted()) {
            return $options;
        }

        $min = self::start();
        $hidden = ['last_month', 'last_3_months', 'this_year', 'custom_month'];

        if (CarbonImmutable::now()->subDay()->lessThan($min)) {
            $hidden[] = 'yesterday';
        }

        if (CarbonImmutable::now()->subWeek()->endOfWeek()->lessThan($min)) {
            $hidden[] = 'last_week';
        }

        return array_diff_key($options, array_flip($hidden));
    }

    private static function featureEnabled(): bool
    {
        try {
            return app(FeatureService::class)->isEnabled(OptionalFeature::LOCAL_REPORTS_CURRENT_MONTH);
        } catch (Throwable) {
            // Fail closed: if the switch can't be read, assume it is on.
            return true;
        }
    }
}
