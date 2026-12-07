<?php

namespace App\Orders;

use App\Models\OrderTypeRow;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * «الخصم حسب نوع الطلب»: one permission per order type (order.discount.type.{code}).
 * A user may discount an order only when they hold order.apply_discount (the general
 * switch) and the permission of the order's type. Mirrors TabPermissions.
 */
class DiscountTypePermissions
{
    public const GROUP = 'الخصم حسب نوع الطلب';

    public const TYPE_PREFIX = 'order.discount.type.';

    public const GENERAL = 'order.apply_discount';

    public const GUARD = 'web';

    public static function forTypeCode(string $code): string
    {
        return self::TYPE_PREFIX.$code;
    }

    /**
     * Permission name => Arabic label for every order type row.
     *
     * @return array<string, string>
     */
    public function catalog(): array
    {
        if (! Schema::hasTable('order_types')) {
            return [];
        }

        $catalog = [];

        foreach (OrderTypeRow::query()->orderBy('id')->get() as $row) {
            $catalog[self::forTypeCode($row->code)] = 'خصم: '.$row->label;
        }

        return $catalog;
    }

    /**
     * Create missing catalog permissions and delete orphaned type permissions.
     *
     * @return list<string> names of the permissions that were created
     */
    public function sync(): array
    {
        if (! Schema::hasTable('order_types')) {
            return [];
        }

        $catalog = $this->catalog();
        $created = [];

        foreach (array_keys($catalog) as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => self::GUARD]);

            if ($permission->wasRecentlyCreated) {
                $created[] = $name;
            }
        }

        Permission::query()
            ->where('guard_name', self::GUARD)
            ->where('name', 'like', self::TYPE_PREFIX.'%')
            ->whereNotIn('name', array_keys($catalog))
            ->get()
            ->each(fn (Permission $permission) => $permission->delete());

        $this->resetCache();

        return $created;
    }

    /**
     * Give permissions to admin and to every role that holds order.apply_discount.
     *
     * @param  list<string>  $permissionNames
     */
    public function grantToDiscountRoles(array $permissionNames): void
    {
        if ($permissionNames === []) {
            return;
        }

        $roles = Role::query()
            ->where('guard_name', self::GUARD)
            ->where(function ($query): void {
                $query->where('name', 'admin')
                    ->orWhereHas('permissions', fn ($permissions) => $permissions->where('name', self::GENERAL));
            })
            ->get();

        foreach ($roles as $role) {
            $role->givePermissionTo($permissionNames);
        }

        $this->resetCache();
    }

    public function ensureForType(OrderTypeRow $row): void
    {
        $name = self::forTypeCode($row->code);
        $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => self::GUARD]);

        if ($permission->wasRecentlyCreated) {
            $this->grantToDiscountRoles([$name]);
        }

        $this->resetCache();
    }

    public function renameForType(string $oldCode, OrderTypeRow $row): void
    {
        $old = Permission::query()
            ->where('name', self::forTypeCode($oldCode))
            ->where('guard_name', self::GUARD)
            ->first();

        $newName = self::forTypeCode($row->code);

        if ($old instanceof Permission && ! Permission::query()->where('name', $newName)->where('guard_name', self::GUARD)->exists()) {
            $old->update(['name' => $newName]);
            $this->resetCache();

            return;
        }

        $this->ensureForType($row);
    }

    public function removeForType(OrderTypeRow $row): void
    {
        Permission::query()
            ->where('name', self::forTypeCode($row->code))
            ->where('guard_name', self::GUARD)
            ->get()
            ->each(fn (Permission $permission) => $permission->delete());

        $this->resetCache();
    }

    private function resetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
