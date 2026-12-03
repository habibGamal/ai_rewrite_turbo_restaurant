<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Custom tax rules by category and order type («ضرائب مخصصة حسب الفئة ونوع الطلب»).
 * Vendor feature starts off; admins receive manage_tax_rules and view_tax_report.
 */
return new class extends Migration
{
    private const FEATURE_KEY = 'feature_tax_rules_enabled';

    /** @var list<string> */
    private const PERMISSIONS = [
        'manage_tax_rules',
        'view_tax_report',
    ];

    public function up(): void
    {
        Schema::create('tax_rules', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name')->nullable();
            $table->decimal('rate', 5, 2);
            $table->boolean('all_categories')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tax_rule_category', function (Blueprint $table) {
            $table->foreignId('tax_rule_id')->constrained('tax_rules')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $table->unique(['tax_rule_id', 'category_id']);
        });

        Schema::create('tax_rule_order_type', function (Blueprint $table) {
            $table->foreignId('tax_rule_id')->constrained('tax_rules')->cascadeOnDelete();
            $table->foreignId('order_type_id')->constrained('order_types')->cascadeOnDelete();
            $table->unique(['tax_rule_id', 'order_type_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('tax_rate', 5, 2)->default(0)->after('item_discount_percent');
            $table->decimal('tax_amount', 12, 2)->default(0)->after('tax_rate');
            $table->unsignedBigInteger('tax_rule_id')->nullable()->after('tax_amount');
        });

        Schema::table('order_return_items', function (Blueprint $table) {
            $table->decimal('tax_amount', 12, 2)->default(0)->after('refund_amount');
        });

        if (Schema::hasTable('settings') && ! DB::table('settings')->where('key', self::FEATURE_KEY)->exists()) {
            DB::table('settings')->insert([
                'key' => self::FEATURE_KEY,
                'value' => 'false',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            Cache::forget('settings.'.self::FEATURE_KEY);
            Cache::forget('settings.all');
        }

        if (Schema::hasTable('permissions')) {
            $adminRole = Role::query()->where('name', 'admin')->first();

            foreach (self::PERMISSIONS as $name) {
                $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
                $adminRole?->givePermissionTo($permission);
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::table('order_return_items', function (Blueprint $table) {
            $table->dropColumn('tax_amount');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['tax_rate', 'tax_amount', 'tax_rule_id']);
        });

        Schema::dropIfExists('tax_rule_order_type');
        Schema::dropIfExists('tax_rule_category');
        Schema::dropIfExists('tax_rules');

        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('key', self::FEATURE_KEY)->delete();
            Cache::forget('settings.'.self::FEATURE_KEY);
            Cache::forget('settings.all');
        }

        if (Schema::hasTable('permissions')) {
            Permission::query()->whereIn('name', self::PERMISSIONS)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
};
