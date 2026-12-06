<?php

use App\Auth\BadgeService;
use App\Enums\SettingKey;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Services\SettingsService;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    // The base test case signs a user in; badge login is for guests.
    auth()->guard('web')->logout();
});

it('shows the badge login page to guests', function () {
    $this->get(route('badge.login'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Auth/BadgeLogin'));
});

it('keeps only a hash of the badge and replaces it on reprint', function () {
    $cashier = User::factory()->cashier()->create();
    $badges = app(BadgeService::class);

    $first = $badges->issue($cashier);
    $second = $badges->issue($cashier);

    expect($first)->toMatch('/^\d{16}$/')
        ->and($cashier->fresh()->badge_hash)->toBe(hash('sha256', $second))
        ->and($badges->find($first))->toBeNull()
        ->and($badges->find($second)?->is($cashier))->toBeTrue();
});

it('logs a cashier into the POS with the badge alone', function () {
    $cashier = User::factory()->cashier()->create();
    $code = app(BadgeService::class)->issue($cashier);

    $this->post(route('badge.login.store'), ['badge' => $code])
        ->assertRedirect(route('orders.index'));

    $this->assertAuthenticatedAs($cashier);
    expect(session(BadgeService::SESSION_KEY))->toBeTrue();
});

it('refuses an unknown badge', function () {
    $this->post(route('badge.login.store'), ['badge' => '1234567890123456'])
        ->assertSessionHasErrors('badge');

    $this->assertGuest();
});

it('refuses a user without the badge login permission', function () {
    $kitchen = User::factory()->kitchen()->create();
    $code = app(BadgeService::class)->issue($kitchen);

    $this->post(route('badge.login.store'), ['badge' => $code])->assertSessionHasErrors('badge');
    $this->assertGuest();
});

it('logs a manager in with the badge alone', function () {
    $admin = User::factory()->admin()->create();
    $code = app(BadgeService::class)->issue($admin);

    expect($admin->can('access_admin_panel'))->toBeTrue();

    $this->post(route('badge.login.store'), ['badge' => $code])
        ->assertRedirect(route('orders.index'));
    $this->assertAuthenticatedAs($admin);
});

it('does not open the admin panel from a badge login', function () {
    $admin = User::factory()->admin()->create([]);
    $code = app(BadgeService::class)->issue($admin);

    $this->post(route('badge.login.store'), ['badge' => $code]);

    $this->get('/admin')->assertRedirect(route('orders.index'));
});

it('opens the admin panel after a password login', function () {
    $admin = User::factory()->admin()->create(['password' => 'secret-pass']);
    $code = app(BadgeService::class)->issue($admin);

    $this->post(route('badge.login.store'), ['badge' => $code]);
    expect(session(BadgeService::SESSION_KEY))->toBeTrue();

    auth()->guard('web')->logout();
    Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'secret-pass'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(session(BadgeService::SESSION_KEY))->toBeNull();
    $this->get('/admin')->assertRedirect('/admin/current-shift-report');
});

it('swaps the signed-in cashier when another badge is scanned', function () {
    $first = User::factory()->cashier()->create();
    $second = User::factory()->cashier()->create();
    $code = app(BadgeService::class)->issue($second);

    actingAs($first);

    $this->post(route('badge.switch'), ['badge' => $code])
        ->assertRedirect(route('orders.index'));

    $this->assertAuthenticatedAs($second);
});

it('never blocks a correct badge after many wrong ones', function () {
    for ($i = 0; $i < 15; $i++) {
        $this->post(route('badge.login.store'), ['badge' => 'x'.$i])->assertSessionHasErrors('badge');
    }

    $cashier = User::factory()->cashier()->create();
    $code = app(BadgeService::class)->issue($cashier);

    $this->post(route('badge.login.store'), ['badge' => $code])->assertRedirect(route('orders.index'));
    $this->assertAuthenticatedAs($cashier);
});

it('prints the badge card once from the users screen', function () {
    $admin = User::factory()->admin()->create();
    $cashier = User::factory()->cashier()->create();
    actingAs($admin);

    Livewire::test(ListUsers::class)
        ->callTableAction('printBadge', $cashier)
        ->assertRedirect(route('users.badge.print', $cashier));

    $cashier->refresh();
    expect($cashier->badge_hash)->not->toBeNull();

    $response = $this->get(route('users.badge.print', $cashier))->assertOk();
    $code = $response->viewData('code');
    expect(hash('sha256', $code))->toBe($cashier->badge_hash);
    $response->assertSee($cashier->name)->assertSee('<svg', false);

    $this->get(route('users.badge.print', $cashier))->assertOk()->assertViewHas('code', null);
});

it('keeps badge sessions away from the profile page', function () {
    $admin = User::factory()->admin()->create(['email' => 'boss@example.com']);
    $code = app(BadgeService::class)->issue($admin);

    $this->post(route('badge.login.store'), ['badge' => $code]);

    $this->get('/profile')->assertRedirect(route('orders.index'));
    $this->patch('/profile', ['name' => 'x', 'email' => 'attacker@example.com'])->assertRedirect(route('orders.index'));

    expect($admin->fresh()->email)->toBe('boss@example.com');
});

it('has no public broadcast test routes', function () {
    $this->get('/test-broadcast')->assertNotFound();
    $this->get('/test-simple')->assertNotFound();
});

it('issues badges with the configured code length and keeps older badges valid', function () {
    $cashier = User::factory()->cashier()->create();
    $other = User::factory()->cashier()->create();
    $badges = app(BadgeService::class);

    $old = $badges->issue($other);
    app(SettingsService::class)->set(SettingKey::BADGE_CODE_LENGTH->value, '10');
    $new = $badges->issue($cashier);

    expect($old)->toMatch('/^\d{16}$/')
        ->and($new)->toMatch('/^\d{10}$/')
        ->and($badges->find($old)?->is($other))->toBeTrue()
        ->and($badges->find($new)?->is($cashier))->toBeTrue();

    $this->post(route('badge.login.store'), ['badge' => $old])
        ->assertRedirect(route('orders.index'));
    $this->assertAuthenticatedAs($other);
});

it('keeps the badge code length inside the allowed range', function () {
    $settings = app(SettingsService::class);
    $badges = app(BadgeService::class);
    $key = SettingKey::BADGE_CODE_LENGTH;

    $settings->set($key->value, '3');
    expect($badges->codeLength())->toBe(4);

    $settings->set($key->value, '99');
    expect($badges->codeLength())->toBe(32);

    expect($key->validate('4'))->toBeTrue()
        ->and($key->validate('32'))->toBeTrue()
        ->and($key->validate('3'))->toBeFalse()
        ->and($key->validate('33'))->toBeFalse();
});

it('issues a 4 digit badge when the code length is 4', function () {
    app(SettingsService::class)->set(SettingKey::BADGE_CODE_LENGTH->value, '4');
    $cashier = User::factory()->cashier()->create();

    $code = app(BadgeService::class)->issue($cashier);

    expect($code)->toMatch('/^\d{4}$/');

    $this->post(route('badge.login.store'), ['badge' => $code])->assertRedirect(route('orders.index'));
    $this->assertAuthenticatedAs($cashier);
});
