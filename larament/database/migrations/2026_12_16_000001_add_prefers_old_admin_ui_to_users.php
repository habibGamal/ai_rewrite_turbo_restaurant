<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user the vendor put on the new admin UI can go back to the old one from
 * the user menu. The choice is kept on the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'prefers_old_admin_ui')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('prefers_old_admin_ui')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'prefers_old_admin_ui')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('prefers_old_admin_ui');
        });
    }
};
