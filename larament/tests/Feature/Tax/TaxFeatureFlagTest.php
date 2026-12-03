<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Filament\Pages\VendorConsole;
use App\Models\User;
use App\Services\FeatureService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

it('defaults the tax rules feature to off with the expected metadata and Inertia prop', function () {
    $features = app(FeatureService::class);

    expect($features->taxRulesEnabled())->toBeFalse()
        ->and(OptionalFeature::standalone())->toContain(OptionalFeature::TAX_RULES)
        ->and(OptionalFeature::TAX_RULES->permissions())->toBe(['manage_tax_rules', 'view_tax_report'])
        ->and(OptionalFeature::fromKey('tax_rules'))->toBe(OptionalFeature::TAX_RULES)
        ->and(OptionalFeature::TAX_RULES->disabledErrorMessage())->toBe('ميزة الضرائب المخصصة غير مفعلة حالياً.')
        ->and(SettingKey::FEATURE_TAX_RULES_ENABLED->isVendorOwned())->toBeTrue()
        ->and(SettingKey::FEATURE_TAX_RULES_ENABLED->label())->toBe('ضرائب مخصصة حسب الفئة ونوع الطلب')
        ->and(SettingKey::FEATURE_TAX_RULES_ENABLED->helperText())->toBe('يتيح تحديد نسبة ضريبة لكل مجموعة من الفئات وأنواع الطلبات، مثل 14% على المعجنات في الصالة.')
        ->and($features->toInertiaProps())->toHaveKey('tax_rules', false);
});

it('seeds manage_tax_rules and view_tax_report for admin and gates them while the feature is off', function () {
    expect(Permission::where('name', 'manage_tax_rules')->exists())->toBeTrue()
        ->and(Permission::where('name', 'view_tax_report')->exists())->toBeTrue();

    $adminRole = Role::where('name', 'admin')->firstOrFail();
    expect($adminRole->hasPermissionTo('manage_tax_rules'))->toBeTrue()
        ->and($adminRole->hasPermissionTo('view_tax_report'))->toBeTrue();

    $admin = User::factory()->admin()->create();
    expect($admin->can('manage_tax_rules'))->toBeFalse()
        ->and($admin->can('view_tax_report'))->toBeFalse();
});

it('toggles the tax rules feature from the vendor console and restores admin permissions', function () {
    $admin = User::factory()->admin()->create();
    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);

    livewire(VendorConsole::class)
        ->assertSuccessful()
        ->assertFormFieldExists('features.'.SettingKey::FEATURE_TAX_RULES_ENABLED->value)
        ->fillForm([
            'features.'.SettingKey::FEATURE_TAX_RULES_ENABLED->value => true,
        ])
        ->call('save')
        ->assertHasNoErrors();

    $features = app(FeatureService::class);
    expect($features->taxRulesEnabled())->toBeTrue()
        ->and($features->toInertiaProps())->toHaveKey('tax_rules', true)
        ->and($admin->can('manage_tax_rules'))->toBeTrue()
        ->and($admin->can('view_tax_report'))->toBeTrue();
});
