<?php

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Shift;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('registers payment method permissions in catalog, migration, and admin role only', function () {
    $permissions = [
        'view_payment_methods',
        'create_payment_methods',
        'update_payment_methods',
        'delete_payment_methods',
    ];

    $catalog = RolesAndPermissionsSeeder::permissionsCatalog()['إدارة المنتجات والقوائم'] ?? [];

    foreach ($permissions as $permission) {
        expect($catalog)->toHaveKey($permission)
            ->and(Permission::query()->where('name', $permission)->exists())->toBeTrue()
            ->and(Role::findByName('admin', 'web')->hasPermissionTo($permission))->toBeTrue()
            ->and(Role::findByName('cashier', 'web')->hasPermissionTo($permission))->toBeFalse()
            ->and(Role::findByName('viewer', 'web')->hasPermissionTo($permission))->toBeFalse()
            ->and(Role::findByName('kitchen', 'web')->hasPermissionTo($permission))->toBeFalse()
            ->and(Role::findByName('watcher', 'web')->hasPermissionTo($permission))->toBeFalse();
    }
});

it('authorizes admin and manager roles while blocking unauthorized users and protecting cash/card and used methods from deletion', function () {
    $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
    $card = PaymentMethod::query()->where('code', 'card')->firstOrFail();
    $unused = PaymentMethod::query()->create([
        'code' => 'unused_pm',
        'label' => 'غير مستخدمة',
        'sort_order' => 10,
    ]);
    $used = PaymentMethod::query()->create([
        'code' => 'used_pm',
        'label' => 'مستخدمة',
        'sort_order' => 11,
    ]);

    $admin = User::factory()->admin()->create();
    $shift = Shift::factory()->create(['user_id' => $admin->id]);
    $order = Order::factory()->create(['shift_id' => $shift->id, 'user_id' => $admin->id]);
    DB::table('payments')->insert([
        'order_id' => $order->id,
        'shift_id' => $shift->id,
        'amount' => 100,
        'method' => 'used_pm',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $managerRole = Role::create(['name' => 'manager', 'guard_name' => 'web']);
    $managerRole->givePermissionTo([
        'access_admin_panel',
        'view_payment_methods',
        'create_payment_methods',
        'update_payment_methods',
        'delete_payment_methods',
    ]);
    $manager = User::factory()->create();
    $manager->syncRoles(['manager']);

    $cashier = User::factory()->cashier()->create();

    expect($manager->can('viewAny', PaymentMethod::class))->toBeTrue()
        ->and($manager->can('create', PaymentMethod::class))->toBeTrue()
        ->and($manager->can('update', $cash))->toBeTrue()
        ->and($manager->can('delete', $unused))->toBeTrue()
        ->and($manager->can('delete', $cash))->toBeFalse()
        ->and($manager->can('delete', $card))->toBeFalse()
        ->and($manager->can('delete', $used))->toBeFalse()
        ->and($admin->can('viewAny', PaymentMethod::class))->toBeTrue()
        ->and($admin->can('create', PaymentMethod::class))->toBeTrue()
        ->and($admin->can('update', $cash))->toBeTrue()
        ->and($cashier->can('viewAny', PaymentMethod::class))->toBeFalse()
        ->and($cashier->can('create', PaymentMethod::class))->toBeFalse()
        ->and($cashier->can('update', $unused))->toBeFalse()
        ->and($cashier->can('delete', $unused))->toBeFalse();
});
