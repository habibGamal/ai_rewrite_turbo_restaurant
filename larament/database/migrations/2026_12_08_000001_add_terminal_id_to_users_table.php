<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional sales point assignment for a user: while multiple terminals are on,
 * an assigned user is locked to this sales point in reports and shift drawers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('terminal_id')->nullable()->after('is_vendor')->constrained('terminals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terminal_id');
        });
    }
};
