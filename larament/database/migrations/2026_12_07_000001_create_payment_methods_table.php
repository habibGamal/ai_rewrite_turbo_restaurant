<?php

use App\Modules\BusinessType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('label');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_protected')->default(false);
            $table->timestamps();
        });

        Schema::create('order_type_payment_method', function (Blueprint $table) {
            $table->foreignId('payment_method_id')->constrained('payment_methods')->cascadeOnDelete();
            $table->foreignId('order_type_id')->constrained('order_types')->cascadeOnDelete();
            $table->primary(['payment_method_id', 'order_type_id']);
        });

        $now = now();

        DB::table('payment_methods')->insert([
            [
                'code' => 'cash',
                'label' => 'كاش',
                'sort_order' => 1,
                'is_active' => true,
                'is_protected' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'card',
                'label' => 'فيزا',
                'sort_order' => 2,
                'is_active' => true,
                'is_protected' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        if ($this->shouldSeedTalabatCard()) {
            DB::table('payment_methods')->insert([
                'code' => 'talabat_card',
                'label' => 'فيزا طلبات',
                'sort_order' => 3,
                'is_active' => true,
                'is_protected' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_type_payment_method');
        Schema::dropIfExists('payment_methods');
    }

    private function shouldSeedTalabatCard(): bool
    {
        $businessType = Schema::hasTable('settings')
            ? DB::table('settings')->where('key', 'business_type')->value('value')
            : null;

        if ($businessType === null || $businessType === '' || $businessType === BusinessType::RESTAURANT->value) {
            return true;
        }

        foreach (['payments', 'refunds', 'external_order_collections'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('method', 'talabat_card')->exists()) {
                return true;
            }
        }

        return false;
    }
};
