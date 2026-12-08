<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The master/slave "node type" feature was removed: drop its settings rows
     * and the `manage_branch` permission that only guarded «إدارة الفروع».
     */
    public function up(): void
    {
        DB::table('settings')->whereIn('key', ['node_type', 'master_node_link'])->delete();

        Permission::query()->where('name', 'manage_branch')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
