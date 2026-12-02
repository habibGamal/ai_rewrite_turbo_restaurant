<?php

use App\Support\ReportVisibility;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Adds the `view_profit` permission and grants it to every existing role that
 * already holds `view_reports` or any `view_*_report` permission (plus `admin`),
 * so existing installations keep seeing profit figures until revoked.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => ReportVisibility::PROFIT_PERMISSION, 'guard_name' => 'web']);

        Role::with('permissions')
            ->get()
            ->filter(fn (Role $role): bool => $role->name === 'admin' || $role->permissions->contains(
                fn (Permission $existing): bool => $existing->name === 'view_reports'
                    || (str_starts_with($existing->name, 'view_') && str_ends_with($existing->name, '_report'))
            ))
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', ReportVisibility::PROFIT_PERMISSION)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
