<?php

namespace App\Http\Middleware;

use App\Auth\BadgeService;
use App\Captain\CaptainStationService;
use App\Enums\SettingKey;
use App\Services\FeatureService;
use App\Services\SettingsService;
use App\Terminals\TerminalSessionResolver;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Spatie\Permission\Models\Permission;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $settingsService = app(SettingsService::class);
        $featureService = app(FeatureService::class);
        $features = $featureService->toInertiaProps();
        $moduleProps = $featureService->moduleInertiaProps();

        // Closures: resolved when the response is built, after the route's
        // middleware ran. A captain station may end a session on the way
        // (CaptainStationDesk), and the page must show who is logged in then.
        $auth = function () use ($request, $featureService): array {
            $user = $request->user();
            $authData = ['user' => $user];

            // Add role and permission data if user is authenticated
            if ($user) {
                // The vendor holds no role; it is granted every permission.
                $grantedPermissions = $user->isVendor()
                    ? Permission::query()->pluck('name')->all()
                    : $user->getAllPermissions()->pluck('name')->toArray();

                $visiblePermissions = array_values(array_filter(
                    $grantedPermissions,
                    fn (string $permission): bool => ! $featureService->isPermissionDisabled($permission),
                ));

                $authData['user'] = array_merge($user->toArray(), [
                    'roles' => $user->getRoleNames()->toArray(),
                    'permissions' => $visiblePermissions,
                    'isAdmin' => $user->isAdmin(),
                ]);
            }

            return $authData;
        };

        return [
            ...parent::share($request),
            'auth' => $auth,
            'features' => $features,
            'modules' => $moduleProps['modules'],
            'businessType' => $moduleProps['business_type'],
            'receiptFooter' => $settingsService->getReceiptFooter(),
            'showPaymentMethodsOnReceipt' => $settingsService->showPaymentMethodsOnReceipt(),
            'receiptShowOrderWord' => $settingsService->receiptShowOrderWord(),
            'scaleBarcodePrefix' => $settingsService->getScaleBarcodePrefix(),
            'tabsOrientation' => $settingsService->getCashierTabsOrientation(),
            'terminal' => $this->terminalProps($featureService),
            'captainMode' => fn (): ?array => $this->captainModeProps($request, $featureService),
        ];
    }

    /**
     * «وضع الكابتن» for the cashier screens. Null while the vendor flag is
     * off, so nothing about it shows.
     *
     * station: this device is a captain station. locked: and nobody is logged
     * in. sessionKind: 'captain' (login through an action) or 'full' (the
     * «دخول» button) while someone is logged in on a station.
     * canMarkDevice: the user may mark / unmark this device.
     *
     * @return array{station: bool, locked: bool, sessionKind: string|null, idleMinutes: int, canMarkDevice: bool}|null
     */
    private function captainModeProps(Request $request, FeatureService $features): ?array
    {
        if (! $features->captainModeEnabled()) {
            return null;
        }

        $stations = app(CaptainStationService::class);
        $station = $stations->isStation($request);
        $user = $request->user();
        $badgeSession = $request->hasSession() && $request->session()->get(BadgeService::SESSION_KEY) === true;

        return [
            'station' => $station,
            'locked' => $station && $user === null,
            'sessionKind' => $stations->sessionKind($request),
            'idleMinutes' => max(
                SettingKey::CAPTAIN_IDLE_MIN_MINUTES,
                min(SettingKey::CAPTAIN_IDLE_MAX_MINUTES, (int) app(SettingsService::class)->get(
                    SettingKey::CAPTAIN_IDLE_MINUTES->value,
                    SettingKey::CAPTAIN_IDLE_MINUTES->defaultValue(),
                )),
            ),
            'canMarkDevice' => $user !== null && ! $badgeSession && $user->can('captain.manage_devices'),
        ];
    }

    /**
     * The drawer of this device, for the cashier screen's bottom bar. Null
     * while multiple terminals are off, so nothing about drawers shows.
     *
     * printAgent: receipts of this drawer go through the Turbo Label app on
     * this PC, so the cashier screen keeps the app running.
     *
     * @return array{id: int, name: string, sessionId: int|null, cashier: string|null, openedAt: string|null, printAgent: bool}|null
     */
    private function terminalProps(FeatureService $features): ?array
    {
        if (! $features->multiTerminalEnabled()) {
            return null;
        }

        $resolver = app(TerminalSessionResolver::class);
        $terminal = $resolver->terminal();

        if ($terminal === null) {
            return null;
        }

        $session = $resolver->current();

        return [
            'id' => $terminal->id,
            'name' => $terminal->name,
            'sessionId' => $session?->id,
            'cashier' => $session?->user?->name,
            'openedAt' => $session?->opened_at->toIso8601String(),
            'printAgent' => $terminal->printsViaAgent(),
        ];
    }
}
