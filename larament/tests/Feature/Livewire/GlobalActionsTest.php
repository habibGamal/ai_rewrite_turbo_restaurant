<?php

use App\Livewire\GlobalActions;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryDailyAggregationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Action;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('shows toCashier only to users with pos.access permission', function () {
    $cashier = User::factory()->cashier()->create();
    actingAs($cashier);

    livewire(GlobalActions::class)
        ->assertActionVisible('toCashier');

    $viewer = User::factory()->viewer()->create();
    actingAs($viewer);

    livewire(GlobalActions::class)
        ->assertActionHidden('toCashier');
});

it('shows openDay when day is closed only to users with inventory.toggle_day permission', function () {
    Product::factory()->create();

    $managerRole = Role::create(['name' => 'inventory_manager', 'guard_name' => 'web']);
    $managerRole->givePermissionTo(['access_admin_panel', 'inventory.toggle_day']);

    $manager = User::factory()->create();
    $manager->syncRoles([$managerRole]);

    actingAs($manager);

    livewire(GlobalActions::class)
        ->assertActionVisible('openDay')
        ->assertActionHidden('closeDay');

    $cashier = User::factory()->cashier()->create();
    actingAs($cashier);

    livewire(GlobalActions::class)
        ->assertActionHidden('openDay')
        ->assertActionHidden('closeDay')
        ->assertActionDisabled('openDay');

    expect(app(InventoryDailyAggregationService::class)->dayStatus())->toBeNull();
});

it('allows a user with inventory.toggle_day to open and close the day', function () {
    $product = Product::factory()->create();
    InventoryItem::create([
        'product_id' => $product->id,
        'quantity' => 10,
    ]);

    $managerRole = Role::create(['name' => 'inventory_manager', 'guard_name' => 'web']);
    $managerRole->givePermissionTo(['access_admin_panel', 'inventory.toggle_day']);

    $manager = User::factory()->create();
    $manager->syncRoles([$managerRole]);

    actingAs($manager);

    livewire(GlobalActions::class)
        ->callAction('openDay')
        ->assertActionHidden('openDay')
        ->assertActionVisible('closeDay');

    expect(app(InventoryDailyAggregationService::class)->dayStatus())->not->toBeNull();

    // Unauthorized user cannot see or run closeDay
    $cashier = User::factory()->cashier()->create();
    actingAs($cashier);

    livewire(GlobalActions::class)
        ->assertActionHidden('closeDay')
        ->assertActionDisabled('closeDay');

    expect(app(InventoryDailyAggregationService::class)->dayStatus())->not->toBeNull();

    actingAs($manager);

    livewire(GlobalActions::class)
        ->callAction('closeDay')
        ->assertActionHidden('closeDay')
        ->assertActionVisible('openDay');

    expect(app(InventoryDailyAggregationService::class)->dayStatus())->toBeNull();
});

it('still shows global actions to admin users', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    livewire(GlobalActions::class)
        ->assertActionVisible('toCashier')
        ->assertActionVisible('openDay')
        ->assertActionHidden('closeDay');

    openInventoryDay();

    livewire(GlobalActions::class)
        ->assertActionVisible('toCashier')
        ->assertActionHidden('openDay')
        ->assertActionVisible('closeDay');
});

it('shows the global actions as icon buttons below the md breakpoint', function () {
    actingAs(User::factory()->admin()->create());

    $component = livewire(GlobalActions::class);

    foreach (['toCashier', 'openDay', 'closeDay'] as $name) {
        $component->assertActionExists($name, fn (Action $action): bool => $action->getLabeledFromBreakpoint() === 'md');
    }
});
