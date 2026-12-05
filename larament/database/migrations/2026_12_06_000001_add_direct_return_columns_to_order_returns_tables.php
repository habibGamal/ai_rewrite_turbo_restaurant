<?php

use App\Mcp\Support\AiViews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_returns', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('order_returns', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->string('order_type', 50)->nullable()->after('order_id');
            $table->uuid('client_uuid')->nullable()->unique()->after('uuid');
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('order_return_items', function (Blueprint $table) {
            $table->foreignId('product_id')->nullable()->after('order_item_id')->constrained()->nullOnDelete();
            $table->decimal('default_unit_price', 10, 2)->nullable()->after('refund_amount');
            $table->decimal('unit_price', 10, 2)->nullable()->after('default_unit_price');
            $table->decimal('unit_cost', 10, 4)->nullable()->after('unit_price');
        });

        if (DB::connection()->getDriverName() !== 'sqlite') {
            AiViews::installAvailable();
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            AiViews::drop();
        }

        Schema::table('order_return_items', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
            $table->dropColumn(['product_id', 'default_unit_price', 'unit_price', 'unit_cost']);
        });

        Schema::table('order_returns', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropUnique(['client_uuid']);
            $table->dropColumn(['order_type', 'client_uuid']);
        });

        DB::table('order_returns')->whereNull('order_id')->delete();

        Schema::table('order_returns', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        if (DB::connection()->getDriverName() !== 'sqlite') {
            AiViews::installAvailable();
        }
    }
};
