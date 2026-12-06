<?php

use App\Auth\BadgeService;
use App\Captain\CaptainStationService;
use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Filament\Pages\VendorConsole;
use App\Filament\Resources\CaptainDevices\CaptainDeviceResource;
use App\Filament\Resources\CaptainDevices\Pages\ListCaptainDevices;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\CaptainDevice;
use App\Models\Order;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\User;
use App\Orders\TabPermissions;
use App\Services\FeatureService;
use App\Services\SettingsService;
use App\Terminals\TerminalDeviceService;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

/** Mark a browser as a captain station and return its cookie token. */
function captainToken(?User $by = null): string
{
    $by ??= User::factory()->admin()->create();

    return (string) app(CaptainStationService::class)->mark(request(), $by)->getValue();
}

function captainOrder(Shift $shift, User $user, string $type = 'takeaway'): Order
{
    return Order::factory()->create([
        'type' => $type,
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
        'shift_id' => $shift->id,
        'user_id' => $user->id,
        'total' => 50,
    ]);
}

beforeEach(function () {
    auth()->guard('web')->logout();
    $this->admin = User::factory()->admin()->create();
    $this->cashier = User::factory()->cashier()->create();
    $this->cashier->givePermissionTo(Permission::findOrCreate(TabPermissions::forKey('type:takeaway'), 'web'));
    $this->badge = app(BadgeService::class)->issue($this->cashier);
    $this->shift = Shift::factory()->active()->create(['user_id' => $this->admin->id]);
});

describe('while the vendor flag is off', function () {
    it('ignores the captain cookie and sends guests to the login page', function () {
        $token = captainToken($this->admin);

        $this->withCookie(CaptainStationService::COOKIE, $token)
            ->get(route('orders.index'))
            ->assertRedirect();

        $this->assertGuest();
    });

    it('shares nothing about captain mode and refuses the new routes', function () {
        actingAs($this->admin);

        $this->get(route('orders.index'))->assertInertia(fn (Assert $page) => $page->where('captainMode', null));
        // The permission belongs to the feature, so it is withheld while the flag is off.
        $this->post(route('captain.device.mark'))->assertForbidden();
        $this->post(route('captain.login'), ['badge' => $this->badge])->assertNotFound();
        $this->post(route('captain.logout'))->assertNotFound();
    });

    it('hides the settings field and the admin list', function () {
        actingAs($this->admin);

        expect(CaptainDeviceResourceVisible())->toBeFalse();
    });
});

function CaptainDeviceResourceVisible(): bool
{
    return CaptainDeviceResource::canAccess();
}

describe('with the vendor flag on', function () {
    beforeEach(function () {
        app(FeatureService::class)->enable(OptionalFeature::CAPTAIN_MODE);
        $this->token = captainToken($this->admin);
        $this->station = fn () => $this->withCredentials()->withCookie(CaptainStationService::COOKIE, $this->token);
    });

    it('sends a guest on an ordinary device to the login page', function () {
        $this->get(route('orders.index'))->assertRedirect();
        $this->assertGuest();
    });

    it('renders the locked cashier screen on a station with only type tabs and open orders', function () {
        $open = captainOrder($this->shift, $this->admin);
        captainOrder($this->shift, $this->admin)->forceFill(['status' => OrderStatus::COMPLETED])->save();

        ($this->station)()->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Orders/Index')
                ->where('captainMode.station', true)
                ->where('captainMode.locked', true)
                ->where('captainMode.sessionKind', null)
                ->where('captainLock.state', 'ready')
                ->where('receivables', [])
                ->where('orders', fn ($orders) => collect($orders)->pluck('id')->all() === [$open->id])
                ->where('tabs', fn ($tabs) => count($tabs) > 0 && collect($tabs)->every(fn ($tab) => $tab['kind'] === 'type'))
            );

        $this->assertGuest();
    });

    it('never shows customer contact details on the locked screen', function () {
        $order = captainOrder($this->shift, $this->admin);

        ($this->station)()->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.0.id', $order->id)
                ->missing('orders.0.customer')
                ->where('orders.0.display.showCustomer', false)
            );
    });

    it('shows the no-shift state with no tabs', function () {
        $this->shift->forceFill(['end_at' => now(), 'closed' => true])->save();

        ($this->station)()->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('captainLock.state', 'no_shift')
                ->where('tabs', [])
                ->where('currentShift', null)
            );
    });

    it('answers a partial reload of the locked screen without logging anyone in', function () {
        $order = captainOrder($this->shift, $this->admin);

        ($this->station)()->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
            'X-Inertia-Partial-Component' => 'Orders/Index',
            'X-Inertia-Partial-Data' => 'orders,tabs',
        ])->get(route('orders.index'))
            ->assertOk()
            ->assertJsonPath('props.orders.0.id', $order->id);

        $this->flushHeaders();

        $this->assertGuest();
    });

    it('sends a logged-out visitor of another POS page on a station back to the locked screen', function () {
        $order = captainOrder($this->shift, $this->admin);

        ($this->station)()->get(route('orders.manage', $order))->assertRedirect('/orders');
    });

    it('still sends a logged-out visitor of a POS page on an ordinary device to the login page', function () {
        $order = captainOrder($this->shift, $this->admin);

        $this->get(route('orders.manage', $order))->assertRedirect('/admin/login');
    });

    it('shows a captain on the cashier screen only the type tabs, mid-step', function () {
        $this->cashier->givePermissionTo(Permission::findOrCreate(TabPermissions::forKey('system:completed'), 'web'));
        actingAs($this->cashier);

        ($this->station)()->withSession([
            BadgeService::SESSION_KEY => true,
            CaptainStationService::SESSION_CAPTAIN_LOGIN => true,
        ])->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
            'X-Inertia-Partial-Component' => 'Orders/Index',
            'X-Inertia-Partial-Data' => 'tabs',
        ])->get(route('orders.index'))
            ->assertOk()
            ->assertJson(fn ($json) => $json->where('props.tabs', fn ($tabs) => collect($tabs)->every(fn ($tab) => $tab['kind'] === 'type'))->etc());
        $this->flushHeaders();

        // A full login keeps the history tabs.
        ($this->station)()->withSession([BadgeService::SESSION_KEY => true, CaptainStationService::SESSION_CAPTAIN_LOGIN => false])
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('tabs', fn ($tabs) => collect($tabs)->contains(fn ($tab) => $tab['key'] === 'system:completed')));
    });

    it('refuses guest posts to the order routes even on a station', function () {
        ($this->station)()->post(route('orders.store'), ['type' => 'takeaway'])->assertRedirect();

        expect(Order::query()->count())->toBe(0);
        $this->assertGuest();
    });

    it('logs a captain in with the badge alone and flags the session', function () {
        ($this->station)()->postJson(route('captain.login'), ['badge' => $this->badge])
            ->assertOk()
            ->assertJson(['ok' => true, 'kind' => 'captain']);

        $this->assertAuthenticatedAs($this->cashier);
        expect(session(BadgeService::SESSION_KEY))->toBeTrue()
            ->and(session(CaptainStationService::SESSION_CAPTAIN_LOGIN))->toBeTrue();
    });

    it('refuses an unknown badge with the usual message', function () {
        ($this->station)()->postJson(route('captain.login'), ['badge' => '99999999'])
            ->assertStatus(422)
            ->assertJsonPath('errors.badge.0', 'هذا البادج غير مفعل.');

        $this->assertGuest();
    });

    it('refuses a badge whose user cannot use the POS', function () {
        $kitchen = User::factory()->kitchen()->create();
        $kitchen->givePermissionTo('user.badge_login');
        $code = app(BadgeService::class)->issue($kitchen);

        ($this->station)()->postJson(route('captain.login'), ['badge' => $code])
            ->assertStatus(422)
            ->assertJsonPath('errors.badge.0', 'هذا البادج غير مفعل.');

        $this->assertGuest();
    });

    it('does not limit wrong attempts', function () {
        foreach (range(1, 15) as $attempt) {
            ($this->station)()->postJson(route('captain.login'), ['badge' => '1111'.$attempt])->assertStatus(422);
        }

        ($this->station)()->postJson(route('captain.login'), ['badge' => $this->badge])->assertOk();
    });

    it('does not open the login on a device that is not a station', function () {
        $this->postJson(route('captain.login'), ['badge' => $this->badge])->assertNotFound();
        $this->assertGuest();
    });

    it('ends a captain session on a full visit to the cashier screen but not on a partial reload', function () {
        ($this->station)()->postJson(route('captain.login'), ['badge' => $this->badge])->assertOk();

        // The test client keeps no session cookie, so each request carries the session flags.
        $captainSession = [
            BadgeService::SESSION_KEY => true,
            CaptainStationService::SESSION_CAPTAIN_LOGIN => true,
        ];

        // Live updates and the poll: partial reloads never log out.
        ($this->station)()->withSession($captainSession)->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? '',
            'X-Inertia-Partial-Component' => 'Orders/Index',
            'X-Inertia-Partial-Data' => 'orders,tabs',
        ])->get(route('orders.index'))->assertOk();
        $this->assertAuthenticatedAs($this->cashier);
        $this->flushHeaders();

        // Any other screen keeps the session.
        $order = captainOrder($this->shift, $this->cashier);
        ($this->station)()->withSession($captainSession)->get(route('orders.manage', $order))->assertOk();
        $this->assertAuthenticatedAs($this->cashier);

        // «رجوع», the redirect after paying and the browser back button: a full visit.
        ($this->station)()->withSession($captainSession)->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('captainMode.locked', true)
                ->where('captainMode.sessionKind', null));

        $this->assertGuest();
        expect(CaptainDevice::query()->count())->toBe(1);
    });

    it('keeps a full login on the cashier screen', function () {
        ($this->station)()->postJson(route('captain.login'), ['badge' => $this->badge, 'kind' => 'full'])
            ->assertOk()->assertJson(['kind' => 'full']);

        expect(session(CaptainStationService::SESSION_CAPTAIN_LOGIN))->toBeNull();

        ($this->station)()->withSession([BadgeService::SESSION_KEY => true])->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('captainMode.locked', false)
                ->where('captainMode.sessionKind', 'full')
                ->where('captainLock', null)
            );

        $this->assertAuthenticatedAs($this->cashier);
    });

    it('treats an e-mail login on a station as a full login', function () {
        actingAs($this->admin);

        ($this->station)()->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.sessionKind', 'full'));

        $this->assertAuthenticatedAs($this->admin);
    });

    it('lets a captain create an order that stays theirs', function () {
        ($this->station)()->postJson(route('captain.login'), ['badge' => $this->badge])->assertOk();

        ($this->station)()->post(route('orders.store'), ['type' => 'takeaway'])->assertRedirect();

        expect(Order::query()->latest('id')->first()->user_id)->toBe($this->cashier->id);
    });

    it('logs out through the captain route and keeps the station cookie', function () {
        ($this->station)()->postJson(route('captain.login'), ['badge' => $this->badge, 'kind' => 'full'])->assertOk();

        $response = ($this->station)()->post(route('captain.logout'))->assertRedirect(route('orders.index'));

        $this->assertGuest();
        expect($response->getCookie(CaptainStationService::COOKIE, false))->toBeNull()
            ->and(CaptainDevice::query()->count())->toBe(1);

        ($this->station)()->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.locked', true));
    });

    it('shares the idle minutes from the setting', function () {
        ($this->station)()->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.idleMinutes', 2));

        app(SettingsService::class)->set(SettingKey::CAPTAIN_IDLE_MINUTES->value, '7');

        ($this->station)()->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.idleMinutes', 7));
    });
});

describe('marking a device', function () {
    beforeEach(function () {
        app(FeatureService::class)->enable(OptionalFeature::CAPTAIN_MODE);
    });

    it('needs the permission', function () {
        actingAs($this->cashier);

        $this->post(route('captain.device.mark'))->assertForbidden();
        expect(CaptainDevice::query()->count())->toBe(0);
    });

    it('marks the browser with a cookie holding only a hash', function () {
        actingAs($this->admin);

        $response = $this->post(route('captain.device.mark'))->assertRedirect(route('orders.index'));
        $response->assertCookie(CaptainStationService::COOKIE);

        $token = $response->getCookie(CaptainStationService::COOKIE, false)->getValue();
        $device = CaptainDevice::query()->sole();

        expect($device->token_hash)->toHaveLength(64)
            ->and($device->token_hash)->not->toBe($token)
            ->and($device->created_by)->toBe($this->admin->id);
    });

    it('refuses a badge session', function () {
        actingAs($this->admin);

        $this->withSession([BadgeService::SESSION_KEY => true])
            ->post(route('captain.device.mark'))
            ->assertForbidden();

        expect(CaptainDevice::query()->count())->toBe(0);
    });

    it('unmarks the browser', function () {
        $token = captainToken($this->admin);
        actingAs($this->admin);

        $this->withCookie(CaptainStationService::COOKIE, $token)
            ->delete(route('captain.device.unmark'))
            ->assertRedirect(route('orders.index'));

        expect(CaptainDevice::query()->count())->toBe(0);
    });

    it('offers the button only to a user with the permission signed in by e-mail', function () {
        actingAs($this->admin);
        $this->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.canMarkDevice', true));

        $this->withSession([BadgeService::SESSION_KEY => true])->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.canMarkDevice', false));

        actingAs($this->cashier);
        $this->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainMode.canMarkDevice', false));
    });
});

describe('the admin list', function () {
    it('is visible only with the flag on and the permission, and removes a station', function () {
        $device = CaptainDevice::query()->create(['name' => 'تابلت الصالة', 'token_hash' => hash('sha256', 'x')]);

        actingAs($this->admin);
        expect(CaptainDeviceResourceVisible())->toBeFalse();

        app(FeatureService::class)->enable(OptionalFeature::CAPTAIN_MODE);
        expect(CaptainDeviceResourceVisible())->toBeTrue();

        actingAs($this->cashier);
        expect(CaptainDeviceResourceVisible())->toBeFalse();

        actingAs($this->admin);
        Livewire::test(ListCaptainDevices::class)
            ->assertCanSeeTableRecords([$device])
            ->callTableAction('delete', $device);

        expect(CaptainDevice::query()->count())->toBe(0);
    });

    it('is switched from the vendor console', function () {
        $vendor = User::factory()->vendor()->create();
        actingAs($vendor);

        Livewire::test(VendorConsole::class)
            ->assertFormFieldExists('features.'.OptionalFeature::CAPTAIN_MODE->value);
    });
});

describe('the idle setting', function () {
    it('defaults to two minutes and accepts one to sixty', function () {
        $key = SettingKey::CAPTAIN_IDLE_MINUTES;

        expect($key->defaultValue())->toBe('2')
            ->and($key->validate('0'))->toBeFalse()
            ->and($key->validate('1'))->toBeTrue()
            ->and($key->validate('60'))->toBeTrue()
            ->and($key->validate('61'))->toBeFalse()
            ->and($key->validate('abc'))->toBeFalse();
    });
});

describe('with multiple sales points', function () {
    beforeEach(function () {
        app(SettingsService::class)->set(SettingKey::FEATURE_MULTI_TERMINAL_ENABLED->value, true);
        app(SettingsService::class)->set(SettingKey::MAX_TERMINALS->value, '3');
        app(FeatureService::class)->enable(OptionalFeature::CAPTAIN_MODE);
        $this->shift->forceFill(['end_at' => now(), 'closed' => true])->save();

        openInventoryDay();
        $this->front = Terminal::query()->create(['name' => 'كاشير ١']);
        $this->token = captainToken($this->admin);
    });

    it('tells a station that is not bound to a sales point', function () {
        $this->withCookie(CaptainStationService::COOKIE, $this->token)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainLock.state', 'no_shift'));

        Shift::factory()->active()->create(['user_id' => $this->admin->id]);

        $this->withCookie(CaptainStationService::COOKIE, $this->token)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainLock.state', 'no_terminal')->where('tabs', []));
    });

    it('tells a bound station whose drawer is closed, then lets a captain take part in the open one', function () {
        $drawerToken = (string) app(TerminalDeviceService::class)->bind(request(), $this->front, $this->admin)->getValue();

        // The shift is started by the cashier who holds the drawer.
        actingAs($this->cashier);
        $this->withCookie(TerminalDeviceService::COOKIE, $drawerToken)
            ->post(route('terminals.open.store'), ['opening_cash' => 100])
            ->assertRedirect(route('orders.index'));
        auth()->guard('web')->logout();
        app()->forgetScopedInstances();

        // Another captain logs in on the station: no handover redirect, the drawer stays with its cashier.
        $other = User::factory()->cashier()->create();
        $other->givePermissionTo(Permission::findOrCreate(TabPermissions::forKey('type:takeaway'), 'web'));
        $otherBadge = app(BadgeService::class)->issue($other);

        $station = fn () => $this->withCredentials()->withCookie(CaptainStationService::COOKIE, $this->token)
            ->withCookie(TerminalDeviceService::COOKIE, $drawerToken);

        $station()->postJson(route('captain.login'), ['badge' => $otherBadge])->assertOk();

        $order = captainOrder(Shift::query()->whereNull('end_at')->sole(), $this->cashier);
        $station()->withSession([BadgeService::SESSION_KEY => true])->get(route('orders.manage', $order))->assertOk();

        // An ordinary device with a badge session still gets the handover screen.
        $this->defaultCookies = [];
        $this->withCookie(TerminalDeviceService::COOKIE, $drawerToken)
            ->withSession([BadgeService::SESSION_KEY => true])
            ->get(route('orders.manage', $order))
            ->assertRedirect(route('terminals.handover'));
    });

    it('shows the closed-drawer state when the bound drawer is not open', function () {
        $drawerToken = (string) app(TerminalDeviceService::class)->bind(request(), $this->front, $this->admin)->getValue();
        Shift::factory()->active()->create(['user_id' => $this->admin->id]);

        $this->withCookie(CaptainStationService::COOKIE, $this->token)
            ->withCookie(TerminalDeviceService::COOKIE, $drawerToken)
            ->get(route('orders.index'))
            ->assertInertia(fn (Assert $page) => $page->where('captainLock.state', 'terminal_closed'));
    });
});
