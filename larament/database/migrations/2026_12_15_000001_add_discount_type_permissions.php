<?php

use App\Orders\DiscountTypePermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * «الخصم حسب نوع الطلب»: one permission per order type. Every existing type is
 * granted to admin and to each role that already holds order.apply_discount, so
 * nothing changes for anyone until a role is unticked on the roles screen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('order_types') || ! Schema::hasTable('permissions')) {
            return;
        }

        $permissions = app(DiscountTypePermissions::class);
        $permissions->sync();
        $permissions->grantToDiscountRoles(array_keys($permissions->catalog()));
    }

    public function down(): void
    {
        Permission::query()
            ->where('guard_name', DiscountTypePermissions::GUARD)
            ->where('name', 'like', DiscountTypePermissions::TYPE_PREFIX.'%')
            ->get()
            ->each(fn (Permission $permission) => $permission->delete());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
