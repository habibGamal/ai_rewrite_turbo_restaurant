<?php

use App\Support\StocktakingVisibility;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds the `stocktaking.view_stock_quantity` permission and grants it to `admin` and to
 * every existing role that already works with stocktakings, so existing installations
 * keep seeing the system quantity until the owner revokes it.
 */
return new class extends Migration
{
    private const STOCKTAKING_PERMISSIONS = ['view_stocktakings', 'create_stocktakings', 'update_stocktakings'];

    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => StocktakingVisibility::STOCK_QUANTITY_PERMISSION, 'guard_name' => 'web']);

        Role::with('permissions')
            ->get()
            ->filter(fn (Role $role): bool => $role->name === 'admin' || $role->permissions->contains(
                fn (Permission $existing): bool => in_array($existing->name, self::STOCKTAKING_PERMISSIONS, true)
            ))
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', StocktakingVisibility::STOCK_QUANTITY_PERMISSION)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
