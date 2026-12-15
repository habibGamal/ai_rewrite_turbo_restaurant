<?php

use App\Enums\SettingKey;
use App\Filament\Pages\VendorConsole;
use App\Models\FeatureFlagAudit;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\AdminUi;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = User::factory()->admin()->create();
    $this->other = User::factory()->admin()->create();
    $this->vendor = User::factory()->vendor()->create();
});

function setAdminUiAudience(string $audience, array $userIds = []): void
{
    $settings = app(SettingsService::class);
    $settings->set(SettingKey::ADMIN_UI_AUDIENCE->value, $audience);
    $settings->set(SettingKey::ADMIN_UI_USER_IDS->value, $userIds);
    AdminUi::flush();
}

it('is off by default for everybody, the vendor included', function () {
    expect(AdminUi::audience())->toBe('off')
        ->and(AdminUi::usesNewUi($this->admin))->toBeFalse()
        ->and(AdminUi::usesNewUi($this->vendor))->toBeFalse()
        ->and(AdminUi::usesNewUi(null))->toBeFalse();
});

it('shows the new UI to the vendor account only at the vendor level', function () {
    setAdminUiAudience('vendor');

    expect(AdminUi::usesNewUi($this->vendor))->toBeTrue()
        ->and(AdminUi::usesNewUi($this->admin))->toBeFalse();
});

it('shows the new UI to the listed users and the vendor at the users level', function () {
    setAdminUiAudience('users', [$this->admin->id]);

    expect(AdminUi::usesNewUi($this->admin))->toBeTrue()
        ->and(AdminUi::usesNewUi($this->vendor))->toBeTrue()
        ->and(AdminUi::usesNewUi($this->other))->toBeFalse();
});

it('shows the new UI to everyone at the everyone level', function () {
    setAdminUiAudience('everyone');

    expect(AdminUi::usesNewUi($this->admin))->toBeTrue()
        ->and(AdminUi::usesNewUi($this->other))->toBeTrue()
        ->and(AdminUi::usesNewUi($this->vendor))->toBeTrue();
});

it('lets a per-user opt-out win over every audience level', function () {
    foreach (['vendor', 'users', 'everyone'] as $audience) {
        setAdminUiAudience($audience, [$this->admin->id]);
        $user = $audience === 'vendor' ? $this->vendor : $this->admin;

        expect(AdminUi::usesNewUi($user))->toBeTrue();

        AdminUi::setPrefersOld($user, true);
        expect(AdminUi::usesNewUi($user->fresh()))->toBeFalse();

        AdminUi::setPrefersOld($user, false);
        expect(AdminUi::usesNewUi($user->fresh()))->toBeTrue();
    }
});

it('does not give the new UI to a user outside the audience who has no opt-out', function () {
    setAdminUiAudience('users', [$this->admin->id]);
    AdminUi::setPrefersOld($this->other, false);

    expect(AdminUi::usesNewUi($this->other->fresh()))->toBeFalse()
        ->and(AdminUi::inAudience($this->other))->toBeFalse();
});

it('falls back to off for an unknown stored audience', function () {
    app(SettingsService::class)->set(SettingKey::ADMIN_UI_AUDIENCE->value, 'sideways');
    AdminUi::flush();

    expect(AdminUi::audience())->toBe('off')->and(AdminUi::usesNewUi($this->vendor))->toBeFalse();
});

it('stores both settings as vendor owned', function () {
    expect(SettingKey::ADMIN_UI_AUDIENCE->isVendorOwned())->toBeTrue()
        ->and(SettingKey::ADMIN_UI_USER_IDS->isVendorOwned())->toBeTrue()
        ->and(SettingKey::ADMIN_UI_AUDIENCE->defaultValue())->toBe('off')
        ->and(SettingKey::ADMIN_UI_AUDIENCE->validate('users'))->toBeTrue()
        ->and(SettingKey::ADMIN_UI_AUDIENCE->validate('nobody'))->toBeFalse();
});

it('saves the audience and users from the vendor console and audits each change', function () {
    actingAs($this->vendor);

    livewire(VendorConsole::class)
        ->assertFormSet(['admin_ui_audience' => 'off'])
        ->assertFormFieldIsHidden('admin_ui_user_ids', 'form')
        ->fillForm(['admin_ui_audience' => 'users'])
        ->assertFormFieldIsVisible('admin_ui_user_ids', 'form')
        ->set('data.admin_ui_user_ids', [$this->admin->id])
        ->call('save')
        ->assertHasNoErrors();

    expect(AdminUi::audience())->toBe('users')
        ->and(AdminUi::userIds())->toBe([$this->admin->id]);

    $audit = FeatureFlagAudit::query()->where('feature_key', 'admin_ui_audience')->sole();
    expect($audit->old_text)->toBe('off')->and($audit->new_text)->toBe('users')->and($audit->user_id)->toBe($this->vendor->id)
        ->and(FeatureFlagAudit::query()->where('feature_key', 'admin_ui_users')->count())->toBe(1);

    // Saving again without changes writes no extra rows.
    livewire(VendorConsole::class)->call('save')->assertHasNoErrors();
    expect(FeatureFlagAudit::query()->whereIn('feature_key', ['admin_ui_audience', 'admin_ui_users'])->count())->toBe(2);
});

it('forgets the user list when the audience leaves the users level', function () {
    setAdminUiAudience('users', [$this->admin->id]);
    actingAs($this->vendor);

    livewire(VendorConsole::class)
        ->fillForm(['admin_ui_audience' => 'everyone'])
        ->call('save')
        ->assertHasNoErrors();

    expect(AdminUi::audience())->toBe('everyone')->and(AdminUi::userIds())->toBe([]);
});

it('shows the new setting in the change log in Arabic', function () {
    expect(VendorConsole::auditKeyLabel('admin_ui_audience'))->toBe('الواجهة الجديدة: الفئة')
        ->and(VendorConsole::auditValueLabel('admin_ui_audience', 'users', null))->toBe('مستخدمون محددون')
        ->and(VendorConsole::auditValueLabel('admin_ui_users', (string) $this->admin->id, null))->toBe($this->admin->name);
});

it('keeps the console section and the setting away from the customer admin', function () {
    actingAs($this->admin);

    get(VendorConsole::getUrl())->assertForbidden();
});

it('offers the user-menu switch only to users inside the audience', function () {
    setAdminUiAudience('users', [$this->admin->id]);

    $inside = $this->actingAs($this->admin)->followingRedirects()->get('/admin');
    $inside->assertSee('الرجوع إلى الواجهة القديمة');

    $outside = $this->actingAs($this->other)->followingRedirects()->get('/admin');
    $outside->assertDontSee('الرجوع إلى الواجهة القديمة')->assertDontSee('تجربة الواجهة الجديدة');
});

it('shows no switch at all while the audience is off', function () {
    actingAs($this->admin);

    $this->followingRedirects()->get('/admin')
        ->assertDontSee('الرجوع إلى الواجهة القديمة')
        ->assertDontSee('تجربة الواجهة الجديدة');
});

it('toggles the opt-out with a POST and redirects to the panel', function () {
    setAdminUiAudience('everyone');
    actingAs($this->admin);

    post(route('filament.admin.admin-ui.toggle'))->assertRedirect('/admin');
    expect($this->admin->fresh()->prefers_old_admin_ui)->toBeTrue()
        ->and(AdminUi::usesNewUi($this->admin->fresh()))->toBeFalse();

    $this->followingRedirects()->get('/admin')->assertSee('تجربة الواجهة الجديدة');

    post(route('filament.admin.admin-ui.toggle'))->assertRedirect('/admin');
    expect($this->admin->fresh()->prefers_old_admin_ui)->toBeFalse()
        ->and(AdminUi::usesNewUi($this->admin->fresh()))->toBeTrue();
});

it('refuses the toggle for users outside the audience and does not accept GET', function () {
    setAdminUiAudience('users', [$this->admin->id]);
    actingAs($this->other);

    post(route('filament.admin.admin-ui.toggle'))->assertForbidden();
    expect($this->other->fresh()->prefers_old_admin_ui)->toBeFalse();

    get('/admin/admin-ui/toggle')->assertStatus(405);
});
