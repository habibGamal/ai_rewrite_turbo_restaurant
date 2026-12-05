<?php

use App\Enums\OptionalFeature;
use App\Filament\Pages\VendorConsole;
use App\Models\FeatureFlagAudit;
use App\Models\OrderTypeRow;
use App\Models\Shift;
use App\Models\User;
use App\Services\FeatureService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

it('starts with direct item returns off and requires the main returns feature', function () {
    $features = app(FeatureService::class);

    expect($features->directItemReturnsEnabled())->toBeFalse()
        ->and(OptionalFeature::standalone())->toContain(OptionalFeature::DIRECT_ITEM_RETURNS)
        ->and(OptionalFeature::DIRECT_ITEM_RETURNS->requiredParent())->toBe(OptionalFeature::RETURNS);
});

it('refuses enabling direct item returns while sales returns are off', function () {
    $features = app(FeatureService::class);

    expect(fn () => $features->enable(OptionalFeature::DIRECT_ITEM_RETURNS))
        ->toThrow(ValidationException::class);

    expect($features->directItemReturnsEnabled())->toBeFalse();
});

it('allows enabling direct item returns when returns are on and disables it with audit when returns turn off', function () {
    $features = app(FeatureService::class);
    $vendor = User::factory()->vendor()->create();
    auth()->login($vendor);

    $features->updateFeatures([
        OptionalFeature::RETURNS->value => true,
        OptionalFeature::DIRECT_ITEM_RETURNS->value => true,
    ], $vendor->id);

    expect($features->directItemReturnsEnabled())->toBeTrue();

    $features->disable(OptionalFeature::RETURNS, $vendor->id);

    expect($features->returnsEnabled())->toBeFalse()
        ->and($features->directItemReturnsEnabled())->toBeFalse();

    $audit = FeatureFlagAudit::query()
        ->where('feature_key', OptionalFeature::DIRECT_ITEM_RETURNS->value)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->old_value)->toBeTrue()
        ->and($audit->new_value)->toBeFalse();
});

it('manages the direct item returns toggle in vendor console', function () {
    $vendor = User::factory()->vendor()->create();
    auth()->login($vendor);

    Livewire::test(VendorConsole::class)
        ->set('data.features.'.OptionalFeature::RETURNS->value, true)
        ->set('data.features.'.OptionalFeature::DIRECT_ITEM_RETURNS->value, true)
        ->call('save')
        ->assertHasNoErrors();

    expect(app(FeatureService::class)->directItemReturnsEnabled())->toBeTrue();

    Livewire::test(VendorConsole::class)
        ->set('data.features.'.OptionalFeature::RETURNS->value, false)
        ->call('save')
        ->assertHasNoErrors();

    expect(app(FeatureService::class)->directItemReturnsEnabled())->toBeFalse();
});

it('seeds order.direct_return for admin only and exposes feature and permission flags to direct sale', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $cashierRole = Role::findByName('cashier', 'web');
    $adminRole = Role::findByName('admin', 'web');

    expect($adminRole->hasPermissionTo('order.direct_return'))->toBeTrue()
        ->and($cashierRole->hasPermissionTo('order.direct_return'))->toBeFalse();

    $admin = User::factory()->admin()->create();
    expect($admin->can('order.direct_return'))->toBeFalse();

    $features = app(FeatureService::class);
    $features->enable(OptionalFeature::RETURNS);
    $features->enable(OptionalFeature::DIRECT_ITEM_RETURNS);

    expect($admin->fresh()->can('order.direct_return'))->toBeTrue()
        ->and($features->toInertiaProps()['direct_item_returns'])->toBeTrue();

    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    expect($cashier->can('order.direct_return'))->toBeFalse();

    $cashier->givePermissionTo('order.direct_return');
    expect($cashier->fresh()->can('order.direct_return'))->toBeTrue();

    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    Shift::factory()->active()->create(['user_id' => $cashier->id]);
    auth()->login($cashier);

    $response = $this->get(route('orders.index'));
    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->where('features.direct_item_returns', true)
        ->where('auth.user.permissions', fn ($perms) => collect($perms)->contains('order.direct_return'))
    );
});
