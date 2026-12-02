<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $key = 'show_payment_methods_on_receipt';

        if (! DB::table('settings')->where('key', $key)->exists()) {
            DB::table('settings')->insert([
                'key' => $key,
                'value' => 'true',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Cache::forget("settings.{$key}");
        Cache::forget('settings.all');
    }

    public function down(): void
    {
        $key = 'show_payment_methods_on_receipt';

        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('key', $key)->delete();
        }

        Cache::forget("settings.{$key}");
        Cache::forget('settings.all');
    }
};
